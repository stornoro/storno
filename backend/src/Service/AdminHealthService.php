<?php

namespace App\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;

/**
 * Cross-tenant health views for the platform super admin: broken ANAF connections, failing
 * documents, the failed message queue and failed background jobs.
 *
 * Plain SQL on purpose: the admin is not tenant-scoped. The ORM SoftDeleteFilter does not
 * apply here, so every query excludes soft-deleted companies and organizations itself.
 */
class AdminHealthService
{
    public const PROBLEMS = ['token', 'sync', 'spv', 'invoices', 'etransport', 'declarations'];
    public const FAILURE_KINDS = ['webhook', 'import', 'backup', 'push'];

    public const TOKEN_EXPIRING_DAYS = 7;
    public const SYNC_STALE_HOURS = 48;
    public const ANAF_WINDOW_DAYS = 30;
    public const FAILURES_WINDOW_DAYS = 7;
    public const MAX_WINDOW_DAYS = 365;

    public const INVOICE_FAILED_STATUSES = ['rejected'];
    public const SUBMISSION_FAILED_STATUSES = ['rejected', 'error'];
    public const ETRANSPORT_FAILED_STATUSES = ['validation_failed', 'upload_failed', 'nok', 'pending_timeout'];
    public const DECLARATION_FAILED_STATUSES = ['error', 'rejected'];

    private const LIST_ERROR_LENGTH = 500;
    private const DETAIL_ERROR_LENGTH = 2000;
    private const DETAIL_ROWS = 20;
    private const QUEUE_LATEST = 50;
    // The by-class breakdown reads a short slice of each body; past this many rows it stops.
    private const QUEUE_BREAKDOWN_SCAN = 10000;

    // How the PHP serializer stores the envelope in messenger_messages.body: addslashes(serialize()),
    // so the NUL around private property names reads as backslash + zero and quotes are escaped.
    private const BODY_MESSAGE_MARKER = 'Envelope\\0message\\";O:';

    public function __construct(
        private readonly Connection $connection,
        #[Autowire(service: 'messenger.receiver_locator')]
        private readonly ContainerInterface $receiverLocator,
    ) {}

    // ------------------------------------------------------------------
    // Summary
    // ------------------------------------------------------------------

    public function summary(): array
    {
        $now = $this->now();
        $soon = $now->modify('+' . self::TOKEN_EXPIRING_DAYS . ' days');
        $staleBefore = $now->modify('-' . self::SYNC_STALE_HOURS . ' hours');
        $anafSince = $now->modify('-' . self::ANAF_WINDOW_DAYS . ' days');
        $failuresSince = $now->modify('-' . self::FAILURES_WINDOW_DAYS . ' days');

        $tokens = $this->connection->fetchAssociative(
            'SELECT
                SUM(CASE WHEN t.expire_at < :now THEN 1 ELSE 0 END) AS expired,
                SUM(CASE WHEN t.expire_at >= :now AND t.expire_at < :soon THEN 1 ELSE 0 END) AS expiring
             FROM anaf_token t
             INNER JOIN `user` u ON u.id = t.user_id AND u.deleted_at IS NULL',
            ['now' => $this->fmt($now), 'soon' => $this->fmt($soon)],
        ) ?: [];

        $companies = $this->connection->fetchAssociative(
            'SELECT
                SUM(x.token_state = \'expired\') AS token_expired,
                SUM(x.token_state = \'expiring\') AS token_expiring,
                SUM(x.p_sync) AS sync_stale,
                SUM(x.p_spv) AS spv_error
             FROM (' . $this->companyStateSql(includeCounts: false) . ') x',
            [
                'now' => $this->fmt($now),
                'soon' => $this->fmt($soon),
                'staleBefore' => $this->fmt($staleBefore),
            ],
        ) ?: [];

        $anafParams = ['since' => $this->fmt($anafSince)];
        $anafTypes = [];
        $this->addStatusParams($anafParams, $anafTypes);

        $failureCounts = [];
        foreach (self::FAILURE_KINDS as $kind) {
            [$from, $params] = $this->failureFromSql($kind, $failuresSince);
            $failureCounts[$kind] = (int) $this->connection->fetchOne('SELECT COUNT(*) ' . $from, $params);
        }

        return [
            'anaf' => [
                'tokensExpired' => (int) ($tokens['expired'] ?? 0),
                'tokensExpiringSoon' => (int) ($tokens['expiring'] ?? 0),
                'companiesTokenExpired' => (int) ($companies['token_expired'] ?? 0),
                'companiesTokenExpiringSoon' => (int) ($companies['token_expiring'] ?? 0),
                'companiesSyncStale' => (int) ($companies['sync_stale'] ?? 0),
                'companiesSpvError' => (int) ($companies['spv_error'] ?? 0),
                'invoicesRejected' => (int) $this->connection->fetchOne(
                    'SELECT COUNT(*) FROM invoice i ' . $this->liveCompanyJoin('i.company_id') . '
                     WHERE i.status IN (:invoiceStatuses) AND i.deleted_at IS NULL
                       AND COALESCE(i.updated_at, i.created_at) >= :since',
                    $anafParams,
                    $anafTypes,
                ),
                'einvoiceSubmissionsFailed' => (int) $this->connection->fetchOne(
                    'SELECT COUNT(*) FROM einvoice_submission s
                     INNER JOIN invoice i ON i.id = s.invoice_id AND i.deleted_at IS NULL
                     ' . $this->liveCompanyJoin('i.company_id') . '
                     WHERE s.status IN (:submissionStatuses) AND s.updated_at >= :since',
                    $anafParams,
                    $anafTypes,
                ),
                'etransportFailed' => (int) $this->connection->fetchOne(
                    'SELECT COUNT(*) FROM delivery_note d ' . $this->liveCompanyJoin('d.company_id') . '
                     WHERE d.etransport_status IN (:etransportStatuses) AND d.deleted_at IS NULL
                       AND COALESCE(d.updated_at, d.created_at) >= :since',
                    $anafParams,
                    $anafTypes,
                ),
                'declarationsFailed' => (int) $this->connection->fetchOne(
                    'SELECT COUNT(*) FROM tax_declaration td ' . $this->liveCompanyJoin('td.company_id') . '
                     WHERE td.status IN (:declarationStatuses) AND td.deleted_at IS NULL
                       AND COALESCE(td.updated_at, td.created_at) >= :since',
                    $anafParams,
                    $anafTypes,
                ),
            ],
            'queue' => [
                'failed' => $this->failedQueueCount(),
                'pending' => $this->pendingQueueCount(),
            ],
            'failures' => $failureCounts,
            'windows' => [
                'anafDays' => self::ANAF_WINDOW_DAYS,
                'failuresDays' => self::FAILURES_WINDOW_DAYS,
                'tokenExpiringDays' => self::TOKEN_EXPIRING_DAYS,
                'syncStaleHours' => self::SYNC_STALE_HOURS,
            ],
            'generatedAt' => $now->format(\DATE_ATOM),
        ];
    }

    // ------------------------------------------------------------------
    // ANAF problems per company
    // ------------------------------------------------------------------

    /**
     * @return array{rows: list<array>, total: int}
     */
    public function anafCompanies(int $page, int $limit, int $days, ?string $problem, ?string $search): array
    {
        $params = $this->companyStateParams($days);
        $types = [];
        $this->addStatusParams($params, $types);

        $filters = [];
        if ($search !== null && $search !== '') {
            $filters[] = '(c.name LIKE :search OR CAST(c.cif AS CHAR) LIKE :searchCif)';
            $params['search'] = '%' . $search . '%';
            $params['searchCif'] = '%' . preg_replace('/^RO/i', '', trim($search)) . '%';
        }

        $problemColumns = array_map(fn (string $p) => 'x.p_' . $p, self::PROBLEMS);
        $where = $problem !== null
            ? 'x.p_' . $problem . ' = 1'
            : '(' . implode(' + ', $problemColumns) . ') > 0';

        $base = 'FROM (' . $this->companyStateSql(includeCounts: true, extraWhere: $filters) . ') x WHERE ' . $where;

        $total = (int) $this->connection->fetchOne('SELECT COUNT(*) ' . $base, $params, $types);

        $rows = $this->connection->fetchAllAssociative(
            'SELECT x.* ' . $base . '
             ORDER BY (' . implode(' + ', $problemColumns) . ') DESC, x.name ASC, x.id ASC
             LIMIT ' . $limit . ' OFFSET ' . (($page - 1) * $limit),
            $params,
            $types,
        );

        $ids = array_column($rows, 'id');
        $since = $this->now()->modify('-' . $days . ' days');
        $lastErrors = $this->lastErrorsByCompany($ids, $since);
        $owners = $this->ownerEmails(array_unique(array_column($rows, 'organization_id')));

        return [
            'rows' => array_map(
                fn (array $r) => $this->serializeCompanyRow($r, $lastErrors, $owners, self::LIST_ERROR_LENGTH),
                $rows,
            ),
            'total' => $total,
        ];
    }

    public function anafCompanyDetail(string $companyId, int $days): ?array
    {
        $params = $this->companyStateParams($days);
        $params['companyId'] = $companyId;
        $types = [];
        $this->addStatusParams($params, $types);

        $row = $this->connection->fetchAssociative(
            'SELECT x.* FROM (' . $this->companyStateSql(includeCounts: true, extraWhere: ['c.id = :companyId']) . ') x',
            $params,
            $types,
        );
        if (!$row) {
            return null;
        }

        $since = $this->now()->modify('-' . $days . ' days');
        $lastErrors = $this->lastErrorsByCompany([$companyId], $since);
        $owners = $this->ownerEmails([$row['organization_id']]);

        $data = $this->serializeCompanyRow($row, $lastErrors, $owners, self::DETAIL_ERROR_LENGTH);
        $data['token']['candidates'] = $this->tokenCandidates($row);
        $data['days'] = $days;
        $data['documents'] = $this->failingDocuments($companyId, $since);

        return $data;
    }

    /**
     * One row per live company with its token state, sync state, SPV error and, when asked, the
     * number of failing documents in the window. p_* columns are 0/1 problem flags.
     *
     * Token rule, same as App\Service\Anaf\AnafTokenResolver: a company in exclusive mode uses only
     * the token bound to it (company.anaf_token_id); otherwise any non-exclusive token held by a
     * member of its organization can serve it, so the latest expiry among those decides.
     *
     * @param list<string> $extraWhere
     */
    private function companyStateSql(bool $includeCounts, array $extraWhere = []): string
    {
        $tokenExpire = 'CASE WHEN c.anaf_token_exclusive = 1 THEN bt.expire_at ELSE st.expire_at END';
        $tokenLastUsed = 'CASE WHEN c.anaf_token_exclusive = 1 THEN bt.last_used_at ELSE st.last_used_at END';

        $counts = $includeCounts
            ? 'COALESCE(inv.n, 0) AS invoices_rejected,
               COALESCE(sub.n, 0) AS submissions_failed,
               COALESCE(et.n, 0) AS etransport_failed,
               COALESCE(dcl.n, 0) AS declarations_failed,'
            : '0 AS invoices_rejected, 0 AS submissions_failed, 0 AS etransport_failed, 0 AS declarations_failed,';

        $countJoins = $includeCounts
            ? 'LEFT JOIN (
                   SELECT i.company_id, COUNT(*) AS n FROM invoice i
                   WHERE i.status IN (:invoiceStatuses) AND i.deleted_at IS NULL
                     AND COALESCE(i.updated_at, i.created_at) >= :since
                   GROUP BY i.company_id
               ) inv ON inv.company_id = c.id
               LEFT JOIN (
                   SELECT i.company_id, COUNT(*) AS n FROM einvoice_submission s
                   INNER JOIN invoice i ON i.id = s.invoice_id AND i.deleted_at IS NULL
                   WHERE s.status IN (:submissionStatuses) AND s.updated_at >= :since
                   GROUP BY i.company_id
               ) sub ON sub.company_id = c.id
               LEFT JOIN (
                   SELECT d.company_id, COUNT(*) AS n FROM delivery_note d
                   WHERE d.etransport_status IN (:etransportStatuses) AND d.deleted_at IS NULL
                     AND COALESCE(d.updated_at, d.created_at) >= :since
                   GROUP BY d.company_id
               ) et ON et.company_id = c.id
               LEFT JOIN (
                   SELECT td.company_id, COUNT(*) AS n FROM tax_declaration td
                   WHERE td.status IN (:declarationStatuses) AND td.deleted_at IS NULL
                     AND COALESCE(td.updated_at, td.created_at) >= :since
                   GROUP BY td.company_id
               ) dcl ON dcl.company_id = c.id'
            : '';

        $where = array_merge(['c.deleted_at IS NULL'], $extraWhere);

        $inner = 'SELECT c.id, c.name, c.cif, c.organization_id, o.name AS organization_name,
                c.sync_enabled, c.last_synced_at, c.created_at,
                c.spv_access_error, c.spv_access_error_at, c.anaf_token_exclusive, c.anaf_token_id,
                ' . $tokenExpire . ' AS token_expire_at,
                ' . $tokenLastUsed . ' AS token_last_used_at,
                ' . $counts . '
                1 AS one
            FROM company c
            INNER JOIN organization o ON o.id = c.organization_id AND o.deleted_at IS NULL
            LEFT JOIN anaf_token bt ON bt.id = c.anaf_token_id
            LEFT JOIN (
                SELECT m.organization_id, MAX(t.expire_at) AS expire_at, MAX(t.last_used_at) AS last_used_at
                FROM anaf_token t
                INNER JOIN organization_membership m ON m.user_id = t.user_id
                WHERE t.exclusive = 0
                GROUP BY m.organization_id
            ) st ON st.organization_id = c.organization_id
            ' . $countJoins . '
            WHERE ' . implode(' AND ', $where);

        return 'SELECT y.*,
                CASE
                    WHEN y.token_expire_at IS NULL THEN \'none\'
                    WHEN y.token_expire_at < :now THEN \'expired\'
                    WHEN y.token_expire_at < :soon THEN \'expiring\'
                    ELSE \'valid\'
                END AS token_state,
                CASE WHEN (y.token_expire_at IS NOT NULL AND y.token_expire_at < :soon)
                       OR (y.token_expire_at IS NULL AND y.sync_enabled = 1) THEN 1 ELSE 0 END AS p_token,
                CASE WHEN y.sync_enabled = 1 AND (y.last_synced_at < :staleBefore
                       OR (y.last_synced_at IS NULL AND y.created_at < :staleBefore)) THEN 1 ELSE 0 END AS p_sync,
                CASE WHEN y.spv_access_error IS NOT NULL AND y.spv_access_error <> \'\' THEN 1 ELSE 0 END AS p_spv,
                CASE WHEN y.invoices_rejected > 0 OR y.submissions_failed > 0 THEN 1 ELSE 0 END AS p_invoices,
                CASE WHEN y.etransport_failed > 0 THEN 1 ELSE 0 END AS p_etransport,
                CASE WHEN y.declarations_failed > 0 THEN 1 ELSE 0 END AS p_declarations
            FROM (' . $inner . ') y';
    }

    private function companyStateParams(int $days): array
    {
        $now = $this->now();

        return [
            'now' => $this->fmt($now),
            'soon' => $this->fmt($now->modify('+' . self::TOKEN_EXPIRING_DAYS . ' days')),
            'staleBefore' => $this->fmt($now->modify('-' . self::SYNC_STALE_HOURS . ' hours')),
            'since' => $this->fmt($now->modify('-' . $days . ' days')),
        ];
    }

    private function addStatusParams(array &$params, array &$types): void
    {
        $params['invoiceStatuses'] = self::INVOICE_FAILED_STATUSES;
        $params['submissionStatuses'] = self::SUBMISSION_FAILED_STATUSES;
        $params['etransportStatuses'] = self::ETRANSPORT_FAILED_STATUSES;
        $params['declarationStatuses'] = self::DECLARATION_FAILED_STATUSES;
        foreach (['invoiceStatuses', 'submissionStatuses', 'etransportStatuses', 'declarationStatuses'] as $key) {
            $types[$key] = ArrayParameterType::STRING;
        }
    }

    private function serializeCompanyRow(array $r, array $lastErrors, array $owners, int $errorLength): array
    {
        $id = $r['id'];
        $problems = array_values(array_filter(self::PROBLEMS, fn (string $p) => (int) $r['p_' . $p] === 1));
        $spvError = $r['spv_access_error'] !== null && $r['spv_access_error'] !== '' ? $r['spv_access_error'] : null;

        return [
            'company' => [
                'id' => $id,
                'name' => $r['name'],
                'cif' => (int) $r['cif'],
            ],
            'organization' => [
                'id' => $r['organization_id'],
                'name' => $r['organization_name'],
                'ownerEmail' => $owners[$r['organization_id']]['email'] ?? null,
                'ownerId' => $owners[$r['organization_id']]['id'] ?? null,
            ],
            'problems' => $problems,
            'token' => [
                'state' => $r['token_state'],
                'expireAt' => $this->iso($r['token_expire_at']),
                'lastUsedAt' => $this->iso($r['token_last_used_at']),
                'exclusive' => (bool) $r['anaf_token_exclusive'],
            ],
            'sync' => [
                'enabled' => (bool) $r['sync_enabled'],
                'lastSyncedAt' => $this->iso($r['last_synced_at']),
                'stale' => (int) $r['p_sync'] === 1,
            ],
            'spv' => [
                'accessError' => $this->truncate($spvError, $errorLength),
                'accessErrorAt' => $spvError !== null ? $this->iso($r['spv_access_error_at']) : null,
            ],
            'invoices' => [
                'rejected' => (int) $r['invoices_rejected'],
                'lastError' => $this->truncate($lastErrors['invoices'][$id] ?? null, $errorLength),
            ],
            'einvoiceSubmissions' => [
                'failed' => (int) $r['submissions_failed'],
                'lastError' => $this->truncate($lastErrors['submissions'][$id] ?? null, $errorLength),
            ],
            'etransport' => [
                'failed' => (int) $r['etransport_failed'],
                'lastError' => $this->truncate($lastErrors['etransport'][$id] ?? null, $errorLength),
            ],
            'declarations' => [
                'failed' => (int) $r['declarations_failed'],
                'lastError' => $this->truncate($lastErrors['declarations'][$id] ?? null, $errorLength),
            ],
        ];
    }

    /**
     * Latest error text of each kind for the given companies.
     *
     * @param list<string> $companyIds
     * @return array{invoices: array<string, ?string>, submissions: array<string, ?string>, etransport: array<string, ?string>, declarations: array<string, ?string>}
     */
    private function lastErrorsByCompany(array $companyIds, \DateTimeImmutable $since): array
    {
        $result = ['invoices' => [], 'submissions' => [], 'etransport' => [], 'declarations' => []];
        if ($companyIds === []) {
            return $result;
        }

        $queries = [
            'invoices' => [
                'SELECT i.company_id, i.anaf_error_message AS msg, COALESCE(i.updated_at, i.created_at) AS ts, i.id
                 FROM invoice i
                 WHERE i.company_id IN (:ids) AND i.status IN (:statuses) AND i.deleted_at IS NULL
                   AND COALESCE(i.updated_at, i.created_at) >= :since',
                self::INVOICE_FAILED_STATUSES,
            ],
            'submissions' => [
                'SELECT i.company_id, s.error_message AS msg, s.updated_at AS ts, s.id
                 FROM einvoice_submission s
                 INNER JOIN invoice i ON i.id = s.invoice_id AND i.deleted_at IS NULL
                 WHERE i.company_id IN (:ids) AND s.status IN (:statuses) AND s.updated_at >= :since',
                self::SUBMISSION_FAILED_STATUSES,
            ],
            'etransport' => [
                'SELECT d.company_id, d.etransport_error_message AS msg, COALESCE(d.updated_at, d.created_at) AS ts, d.id
                 FROM delivery_note d
                 WHERE d.company_id IN (:ids) AND d.etransport_status IN (:statuses) AND d.deleted_at IS NULL
                   AND COALESCE(d.updated_at, d.created_at) >= :since',
                self::ETRANSPORT_FAILED_STATUSES,
            ],
            'declarations' => [
                'SELECT td.company_id, td.error_message AS msg, COALESCE(td.updated_at, td.created_at) AS ts, td.id
                 FROM tax_declaration td
                 WHERE td.company_id IN (:ids) AND td.status IN (:statuses) AND td.deleted_at IS NULL
                   AND COALESCE(td.updated_at, td.created_at) >= :since',
                self::DECLARATION_FAILED_STATUSES,
            ],
        ];

        foreach ($queries as $kind => [$sql, $statuses]) {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT r.company_id, r.msg FROM (
                     SELECT q.company_id, q.msg,
                            ROW_NUMBER() OVER (PARTITION BY q.company_id ORDER BY q.ts DESC, q.id DESC) AS rn
                     FROM (' . $sql . ') q
                     WHERE q.msg IS NOT NULL AND q.msg <> \'\'
                 ) r WHERE r.rn = 1',
                ['ids' => array_values($companyIds), 'statuses' => $statuses, 'since' => $this->fmt($since)],
                ['ids' => ArrayParameterType::STRING, 'statuses' => ArrayParameterType::STRING],
            );
            foreach ($rows as $row) {
                $result[$kind][$row['company_id']] = $row['msg'];
            }
        }

        return $result;
    }

    /**
     * @param list<string> $organizationIds
     * @return array<string, array{email: string, id: string}> organization id => first owner
     */
    private function ownerEmails(array $organizationIds): array
    {
        if ($organizationIds === []) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT m.organization_id, u.email, u.id AS user_id
             FROM organization_membership m
             INNER JOIN `user` u ON u.id = m.user_id
             WHERE m.organization_id IN (:ids) AND m.role = \'owner\'
             ORDER BY m.joined_at ASC',
            ['ids' => array_values($organizationIds)],
            ['ids' => ArrayParameterType::STRING],
        );

        $owners = [];
        foreach ($rows as $row) {
            $owners[$row['organization_id']] ??= ['email' => $row['email'], 'id' => $row['user_id']];
        }

        return $owners;
    }

    /**
     * Every token that could serve the company under the resolver rule, best first.
     */
    private function tokenCandidates(array $company): array
    {
        if ((int) $company['anaf_token_exclusive'] === 1) {
            $rows = $company['anaf_token_id'] === null ? [] : $this->connection->fetchAllAssociative(
                'SELECT t.id, t.label, t.expire_at, t.last_used_at, t.exclusive, t.validated_cifs,
                        (t.refresh_token IS NOT NULL) AS has_refresh, u.email
                 FROM anaf_token t INNER JOIN `user` u ON u.id = t.user_id
                 WHERE t.id = :id',
                ['id' => $company['anaf_token_id']],
            );
        } else {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT t.id, t.label, t.expire_at, t.last_used_at, t.exclusive, t.validated_cifs,
                        (t.refresh_token IS NOT NULL) AS has_refresh, u.email
                 FROM anaf_token t
                 INNER JOIN `user` u ON u.id = t.user_id
                 INNER JOIN organization_membership m ON m.user_id = t.user_id
                 WHERE m.organization_id = :org AND t.exclusive = 0
                 ORDER BY t.expire_at DESC',
                ['org' => $company['organization_id']],
            );
        }

        $cif = (int) $company['cif'];
        $now = $this->now();
        $soon = $now->modify('+' . self::TOKEN_EXPIRING_DAYS . ' days');

        return array_map(function (array $t) use ($cif, $now, $soon) {
            $cifs = json_decode((string) $t['validated_cifs'], true);
            $expireAt = $t['expire_at'] !== null ? new \DateTimeImmutable($t['expire_at']) : null;

            return [
                'id' => $t['id'],
                'label' => $t['label'],
                'userEmail' => $t['email'],
                'state' => match (true) {
                    $expireAt === null => 'none',
                    $expireAt < $now => 'expired',
                    $expireAt < $soon => 'expiring',
                    default => 'valid',
                },
                'expireAt' => $this->iso($t['expire_at']),
                'lastUsedAt' => $this->iso($t['last_used_at']),
                'exclusive' => (bool) $t['exclusive'],
                'hasRefreshToken' => (bool) $t['has_refresh'],
                'validatedForCif' => is_array($cifs) && in_array($cif, array_map('intval', $cifs), true),
            ];
        }, $rows);
    }

    private function failingDocuments(string $companyId, \DateTimeImmutable $since): array
    {
        $params = ['id' => $companyId, 'since' => $this->fmt($since)];
        $limit = ' LIMIT ' . self::DETAIL_ROWS;

        $invoices = $this->connection->fetchAllAssociative(
            'SELECT i.id, i.number, i.issue_date, i.status, i.anaf_status, i.anaf_error_message AS error,
                    COALESCE(i.updated_at, i.created_at) AS ts
             FROM invoice i
             WHERE i.company_id = :id AND i.status IN (:statuses) AND i.deleted_at IS NULL
               AND COALESCE(i.updated_at, i.created_at) >= :since
             ORDER BY ts DESC, i.id DESC' . $limit,
            $params + ['statuses' => self::INVOICE_FAILED_STATUSES],
            ['statuses' => ArrayParameterType::STRING],
        );

        $submissions = $this->connection->fetchAllAssociative(
            'SELECT s.id, s.invoice_id, i.number, i.issue_date, s.status, s.provider, s.error_message AS error,
                    s.updated_at AS ts
             FROM einvoice_submission s
             INNER JOIN invoice i ON i.id = s.invoice_id AND i.deleted_at IS NULL
             WHERE i.company_id = :id AND s.status IN (:statuses) AND s.updated_at >= :since
             ORDER BY s.updated_at DESC, s.id DESC' . $limit,
            $params + ['statuses' => self::SUBMISSION_FAILED_STATUSES],
            ['statuses' => ArrayParameterType::STRING],
        );

        $notes = $this->connection->fetchAllAssociative(
            'SELECT d.id, d.number, d.issue_date, d.etransport_status, d.etransport_upload_id,
                    d.etransport_error_message AS error, COALESCE(d.updated_at, d.created_at) AS ts
             FROM delivery_note d
             WHERE d.company_id = :id AND d.etransport_status IN (:statuses) AND d.deleted_at IS NULL
               AND COALESCE(d.updated_at, d.created_at) >= :since
             ORDER BY ts DESC, d.id DESC' . $limit,
            $params + ['statuses' => self::ETRANSPORT_FAILED_STATUSES],
            ['statuses' => ArrayParameterType::STRING],
        );

        $declarations = $this->connection->fetchAllAssociative(
            'SELECT td.id, td.type, td.year, td.month, td.period_type, td.status, td.error_message AS error,
                    td.submitted_at, td.created_at, COALESCE(td.updated_at, td.created_at) AS ts
             FROM tax_declaration td
             WHERE td.company_id = :id AND td.status IN (:statuses) AND td.deleted_at IS NULL
               AND COALESCE(td.updated_at, td.created_at) >= :since
             ORDER BY ts DESC, td.id DESC' . $limit,
            $params + ['statuses' => self::DECLARATION_FAILED_STATUSES],
            ['statuses' => ArrayParameterType::STRING],
        );

        $len = self::DETAIL_ERROR_LENGTH;

        return [
            'invoices' => array_map(fn (array $r) => [
                'id' => $r['id'],
                'number' => $r['number'],
                'date' => $r['issue_date'],
                'status' => $r['status'],
                'anafStatus' => $r['anaf_status'],
                'errorMessage' => $this->truncate($r['error'], $len),
                'updatedAt' => $this->iso($r['ts']),
            ], $invoices),
            'einvoiceSubmissions' => array_map(fn (array $r) => [
                'id' => $r['id'],
                'invoiceId' => $r['invoice_id'],
                'number' => $r['number'],
                'date' => $r['issue_date'],
                'status' => $r['status'],
                'provider' => $r['provider'],
                'errorMessage' => $this->truncate($r['error'], $len),
                'updatedAt' => $this->iso($r['ts']),
            ], $submissions),
            'etransport' => array_map(fn (array $r) => [
                'id' => $r['id'],
                'number' => $r['number'],
                'date' => $r['issue_date'],
                'status' => $r['etransport_status'],
                'uploadId' => $r['etransport_upload_id'],
                'errorMessage' => $this->truncate($r['error'], $len),
                'updatedAt' => $this->iso($r['ts']),
            ], $notes),
            'declarations' => array_map(fn (array $r) => [
                'id' => $r['id'],
                'number' => $this->declarationLabel($r),
                'date' => $this->iso($r['submitted_at'] ?? $r['created_at']),
                'status' => $r['status'],
                'type' => $r['type'],
                'year' => (int) $r['year'],
                'month' => (int) $r['month'],
                'periodType' => $r['period_type'],
                'errorMessage' => $this->truncate($r['error'], $len),
                'updatedAt' => $this->iso($r['ts']),
            ], $declarations),
        ];
    }

    private function declarationLabel(array $r): string
    {
        return sprintf('%s %04d-%02d', strtoupper((string) $r['type']), (int) $r['year'], (int) $r['month']);
    }

    // ------------------------------------------------------------------
    // Queue
    // ------------------------------------------------------------------

    public function queue(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, headers, body, created_at FROM messenger_messages
             WHERE queue_name = \'failed\'
             ORDER BY id DESC LIMIT ' . self::QUEUE_LATEST,
        );

        $messages = array_map(function (array $r) {
            $decoded = $this->decodeFailedMessage((string) $r['headers'], (string) $r['body']);

            return [
                'id' => (int) $r['id'],
                'messageClass' => $decoded['messageClass'],
                'failedAt' => $this->iso($r['created_at']),
                'errorClass' => $decoded['errorClass'],
                'errorMessage' => $this->truncate($decoded['errorMessage'], self::LIST_ERROR_LENGTH),
                'retryCount' => $decoded['retryCount'],
                'originalTransport' => $decoded['originalTransport'],
            ];
        }, $rows);

        // Only a short slice of each body around the message marker leaves the database.
        $slices = $this->connection->fetchAllAssociative(
            'SELECT headers, SUBSTRING(body, LOCATE(:marker, body), 400) AS slice
             FROM messenger_messages
             WHERE queue_name = \'failed\'
             ORDER BY id DESC LIMIT ' . self::QUEUE_BREAKDOWN_SCAN,
            ['marker' => self::BODY_MESSAGE_MARKER],
        );

        $byClass = [];
        foreach ($slices as $s) {
            $class = $this->messageClassFromHeaders((string) $s['headers'])
                ?? $this->messageClassFromSlice((string) $s['slice'])
                ?? 'unknown';
            $byClass[$class] = ($byClass[$class] ?? 0) + 1;
        }
        arsort($byClass);

        $failed = $this->failedQueueCount();

        return [
            'failed' => $failed,
            'pending' => $this->pendingQueueCount(),
            'asyncTransport' => $this->asyncTransportKind(),
            'messages' => $messages,
            'byClass' => array_map(
                fn (string $class, int $count) => ['messageClass' => $class, 'count' => $count],
                array_keys($byClass),
                array_values($byClass),
            ),
            'byClassScanned' => count($slices),
            'byClassTruncated' => $failed > count($slices),
        ];
    }

    public function failedQueueCount(): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM messenger_messages WHERE queue_name = \'failed\'',
        );
    }

    /**
     * Messages waiting on the async transport. Doctrine: undelivered rows outside the failed queue.
     * Redis or another counting transport: its own count. Null when it cannot be read.
     */
    public function pendingQueueCount(): ?int
    {
        try {
            $transport = $this->asyncTransport();
            if ($transport instanceof DoctrineTransport) {
                return (int) $this->connection->fetchOne(
                    'SELECT COUNT(*) FROM messenger_messages WHERE queue_name <> \'failed\' AND delivered_at IS NULL',
                );
            }
            if ($transport instanceof MessageCountAwareInterface) {
                return $transport->getMessageCount();
            }
        } catch (\Throwable) {
        }

        return null;
    }

    private function asyncTransport(): ?object
    {
        return $this->receiverLocator->has('async') ? $this->receiverLocator->get('async') : null;
    }

    private function asyncTransportKind(): string
    {
        try {
            $transport = $this->asyncTransport();
        } catch (\Throwable) {
            return 'unknown';
        }

        return match (true) {
            $transport instanceof DoctrineTransport => 'doctrine',
            $transport !== null && str_contains($transport::class, 'Redis') => 'redis',
            default => 'unknown',
        };
    }

    /**
     * Reads the message class, the last error and the retry count of a failed envelope without
     * unserializing it: from the headers when the transport serializer writes them, otherwise
     * from the length-prefixed strings of the PHP-serialized body.
     *
     * @return array{messageClass: ?string, errorClass: ?string, errorMessage: ?string, retryCount: int, originalTransport: ?string}
     */
    private function decodeFailedMessage(string $headersJson, string $body): array
    {
        $result = [
            'messageClass' => null,
            'errorClass' => null,
            'errorMessage' => null,
            'retryCount' => 0,
            'originalTransport' => null,
        ];

        $headers = json_decode($headersJson, true);
        if (is_array($headers) && isset($headers['type'])) {
            $result['messageClass'] = (string) $headers['type'];
            $errors = $this->stampHeader($headers, 'ErrorDetailsStamp');
            if ($errors !== []) {
                $last = end($errors);
                $result['errorClass'] = $last['exceptionClass'] ?? null;
                $result['errorMessage'] = $last['exceptionMessage'] ?? null;
            }
            foreach ($this->stampHeader($headers, 'RedeliveryStamp') as $stamp) {
                $result['retryCount'] = max($result['retryCount'], (int) ($stamp['retryCount'] ?? 0));
            }
            $sent = $this->stampHeader($headers, 'SentToFailureTransportStamp');
            if ($sent !== []) {
                $result['originalTransport'] = end($sent)['originalReceiverName'] ?? null;
            }

            return $result;
        }

        $raw = $this->rawSerializedBody($body);
        if ($raw === null) {
            return $result;
        }

        if (preg_match('/Envelope\x00message";O:\d+:"([^"]+)"/', $raw, $m)) {
            $result['messageClass'] = $m[1];
        }

        $errorClasses = $this->serializedStrings($raw, 'ErrorDetailsStamp' . "\x00" . 'exceptionClass');
        $errorMessages = $this->serializedStrings($raw, 'ErrorDetailsStamp' . "\x00" . 'exceptionMessage');
        $result['errorClass'] = $errorClasses !== [] ? end($errorClasses) : null;
        $result['errorMessage'] = $errorMessages !== [] ? end($errorMessages) : null;

        if (preg_match_all('/RedeliveryStamp\x00retryCount";i:(\d+);/', $raw, $m)) {
            $result['retryCount'] = max(array_map('intval', $m[1]));
        }

        $transports = $this->serializedStrings($raw, 'SentToFailureTransportStamp' . "\x00" . 'originalReceiverName');
        $result['originalTransport'] = $transports !== [] ? end($transports) : null;

        return $result;
    }

    private function stampHeader(array $headers, string $shortName): array
    {
        $value = $headers['X-Message-Stamp-Symfony\\Component\\Messenger\\Stamp\\' . $shortName] ?? null;
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    private function rawSerializedBody(string $body): ?string
    {
        if (str_starts_with($body, 'O:')) {
            return stripslashes($body);
        }

        // The PHP serializer base64-encodes bodies that are not valid UTF-8.
        $decoded = base64_decode($body, true);
        if ($decoded !== false && str_starts_with($decoded, 'O:')) {
            return stripslashes($decoded);
        }

        return null;
    }

    /**
     * Values of a serialized private string property, read by their byte-length prefix so quotes
     * and semicolons inside the value do not matter.
     *
     * @return list<string>
     */
    private function serializedStrings(string $raw, string $property): array
    {
        $values = [];
        $needle = $property . '";s:';
        $offset = 0;
        while (($pos = strpos($raw, $needle, $offset)) !== false) {
            $start = $pos + strlen($needle);
            if (!preg_match('/\G(\d+):"/', $raw, $m, 0, $start)) {
                $offset = $start;
                continue;
            }
            $length = (int) $m[1];
            $values[] = substr($raw, $start + strlen($m[0]), $length);
            $offset = $start + strlen($m[0]) + $length;
        }

        return $values;
    }

    private function messageClassFromHeaders(string $headersJson): ?string
    {
        $headers = json_decode($headersJson, true);

        return is_array($headers) && isset($headers['type']) ? (string) $headers['type'] : null;
    }

    private function messageClassFromSlice(string $slice): ?string
    {
        if ($slice === '') {
            return null;
        }

        return preg_match('/^Envelope\x00message";O:\d+:"([^"]+)"/', stripslashes($slice), $m) ? $m[1] : null;
    }

    // ------------------------------------------------------------------
    // Background failures
    // ------------------------------------------------------------------

    /**
     * @return array{rows: list<array>, total: int}
     */
    public function failures(string $kind, int $days, int $page, int $limit): array
    {
        $since = $this->now()->modify('-' . $days . ' days');
        [$from, $params] = $this->failureFromSql($kind, $since);

        $total = (int) $this->connection->fetchOne('SELECT COUNT(*) ' . $from, $params);

        $select = match ($kind) {
            'webhook' => 'SELECT d.id, d.status, d.error_message AS error, d.triggered_at AS occurred_at,
                    d.event_type, d.attempt, d.response_status_code, e.url,
                    c.id AS company_id, c.name AS company_name, c.cif AS company_cif,
                    o.id AS organization_id, o.name AS organization_name,
                    NULL AS user_id, NULL AS user_email',
            'import' => 'SELECT j.id, j.status, JSON_EXTRACT(j.errors, \'$[0]\') AS error,
                    COALESCE(j.updated_at, j.created_at) AS occurred_at,
                    j.import_type, j.source, j.original_filename, j.error_count, j.total_rows,
                    c.id AS company_id, c.name AS company_name, c.cif AS company_cif,
                    o.id AS organization_id, o.name AS organization_name,
                    u.id AS user_id, u.email AS user_email',
            'backup' => 'SELECT b.id, b.status, b.error_message AS error,
                    COALESCE(b.updated_at, b.created_at) AS occurred_at,
                    b.type AS backup_type, b.current_step,
                    c.id AS company_id, c.name AS company_name, c.cif AS company_cif,
                    o.id AS organization_id, o.name AS organization_name,
                    u.id AS user_id, u.email AS user_email',
            'push' => 'SELECT n.id, \'push_error\' AS status, n.push_error AS error, n.created_at AS occurred_at,
                    n.type AS notification_type, n.title,
                    c.id AS company_id, c.name AS company_name, c.cif AS company_cif,
                    COALESCE(o.id, mo.id) AS organization_id, COALESCE(o.name, mo.name) AS organization_name,
                    u.id AS user_id, u.email AS user_email',
        };

        $rows = $this->connection->fetchAllAssociative(
            // Column 1 is the row id of every kind; a bare "id" would be ambiguous across the joins.
            $select . ' ' . $from . ' ORDER BY occurred_at DESC, 1 DESC
             LIMIT ' . $limit . ' OFFSET ' . (($page - 1) * $limit),
            $params,
        );

        return [
            'rows' => array_map(fn (array $r) => $this->serializeFailure($kind, $r), $rows),
            'total' => $total,
        ];
    }

    /**
     * FROM and WHERE of one failure kind, shared by the list and the summary counters.
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private function failureFromSql(string $kind, \DateTimeImmutable $since): array
    {
        $params = ['since' => $this->fmt($since)];

        $from = match ($kind) {
            'webhook' => 'FROM webhook_delivery d
                INNER JOIN webhook_endpoint e ON e.id = d.endpoint_id
                INNER JOIN company c ON c.id = e.company_id AND c.deleted_at IS NULL
                INNER JOIN organization o ON o.id = c.organization_id AND o.deleted_at IS NULL
                WHERE d.status = \'failed\' AND d.triggered_at >= :since',
            'import' => 'FROM import_job j
                INNER JOIN company c ON c.id = j.company_id AND c.deleted_at IS NULL
                INNER JOIN organization o ON o.id = c.organization_id AND o.deleted_at IS NULL
                LEFT JOIN `user` u ON u.id = j.created_by_id
                WHERE j.status = \'failed\' AND COALESCE(j.updated_at, j.created_at) >= :since',
            'backup' => 'FROM backup_job b
                INNER JOIN company c ON c.id = b.company_id AND c.deleted_at IS NULL
                INNER JOIN organization o ON o.id = c.organization_id AND o.deleted_at IS NULL
                LEFT JOIN `user` u ON u.id = COALESCE(b.initiated_by_id, b.created_by_id)
                WHERE b.status = \'failed\' AND COALESCE(b.updated_at, b.created_at) >= :since',
            // A notification belongs to a user; the company comes from data.companyId when the
            // notification carries one, otherwise the organization is the user's first membership.
            'push' => 'FROM notification n
                LEFT JOIN `user` u ON u.id = n.user_id
                LEFT JOIN company c ON c.id = JSON_UNQUOTE(JSON_EXTRACT(n.data, \'$.companyId\')) AND c.deleted_at IS NULL
                LEFT JOIN organization o ON o.id = c.organization_id AND o.deleted_at IS NULL
                LEFT JOIN organization mo ON mo.id = (
                    SELECT m.organization_id FROM organization_membership m
                    WHERE m.user_id = n.user_id ORDER BY m.joined_at ASC LIMIT 1
                )
                WHERE n.push_error IS NOT NULL AND n.push_error <> \'\' AND n.created_at >= :since',
            default => throw new \InvalidArgumentException('Unknown failure kind: ' . $kind),
        };

        return [$from, $params];
    }

    private function serializeFailure(string $kind, array $r): array
    {
        $details = match ($kind) {
            'webhook' => [
                'eventType' => $r['event_type'],
                'url' => $this->urlWithoutQuery($r['url']),
                'attempt' => (int) $r['attempt'],
                'responseStatusCode' => $r['response_status_code'] !== null ? (int) $r['response_status_code'] : null,
            ],
            'import' => [
                'importType' => $r['import_type'],
                'source' => $r['source'],
                'originalFilename' => $r['original_filename'],
                'errorCount' => (int) $r['error_count'],
                'totalRows' => (int) $r['total_rows'],
            ],
            'backup' => [
                'type' => $r['backup_type'],
                'currentStep' => $r['current_step'],
            ],
            'push' => [
                'notificationType' => $r['notification_type'],
                'title' => $r['title'],
            ],
        };

        $error = $kind === 'import' ? $this->importErrorText($r['error']) : $r['error'];

        return [
            'id' => $r['id'],
            'kind' => $kind,
            'status' => $r['status'],
            'occurredAt' => $this->iso($r['occurred_at']),
            'error' => $this->truncate($error, self::LIST_ERROR_LENGTH),
            'organization' => $r['organization_id'] !== null
                ? ['id' => $r['organization_id'], 'name' => $r['organization_name']]
                : null,
            'company' => $r['company_id'] !== null
                ? ['id' => $r['company_id'], 'name' => $r['company_name'], 'cif' => (int) $r['company_cif']]
                : null,
            'user' => $r['user_id'] !== null ? ['id' => $r['user_id'], 'email' => $r['user_email']] : null,
            'details' => $details,
        ];
    }

    /**
     * ImportJob::$errors holds either plain strings or {row, field, message} entries.
     */
    private function importErrorText(?string $firstErrorJson): ?string
    {
        if ($firstErrorJson === null) {
            return null;
        }
        $first = json_decode($firstErrorJson, true);
        if (is_string($first)) {
            return $first;
        }
        if (is_array($first)) {
            $message = $first['message'] ?? null;
            if (!is_string($message)) {
                return json_encode($first, JSON_UNESCAPED_UNICODE) ?: null;
            }
            $where = array_filter([
                isset($first['row']) && $first['row'] ? 'row ' . $first['row'] : null,
                isset($first['field']) && $first['field'] ? (string) $first['field'] : null,
            ]);

            return $where !== [] ? implode(', ', $where) . ': ' . $message : $message;
        }

        return null;
    }

    private function urlWithoutQuery(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }
        $cut = strcspn($url, '?#');

        return substr($url, 0, $cut);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function liveCompanyJoin(string $companyColumn): string
    {
        return 'INNER JOIN company c ON c.id = ' . $companyColumn . ' AND c.deleted_at IS NULL
                INNER JOIN organization o ON o.id = c.organization_id AND o.deleted_at IS NULL';
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable();
    }

    private function fmt(\DateTimeImmutable $date): string
    {
        return $date->format('Y-m-d H:i:s');
    }

    private function iso(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return (new \DateTimeImmutable($value))->format(\DATE_ATOM);
        } catch (\Throwable) {
            return null;
        }
    }

    private function truncate(?string $text, int $length): ?string
    {
        if ($text === null) {
            return null;
        }

        return mb_strlen($text) > $length ? mb_substr($text, 0, $length - 1) . '…' : $text;
    }
}
