<?php

namespace App\Tests\Unit;

use App\Util\LineItemKey;
use PHPUnit\Framework\TestCase;

class LineItemKeyTest extends TestCase
{
    /** @dataProvider descriptions */
    public function testParse(string $description, string $key, string $name, ?string $from, ?string $to): void
    {
        $parsed = LineItemKey::parse($description);

        $this->assertSame($key, $parsed['key']);
        $this->assertSame($name, $parsed['name']);
        $this->assertSame($from, $parsed['periodFrom']?->format('Y-m-d'));
        $this->assertSame($to, $parsed['periodTo']?->format('Y-m-d'));
    }

    public static function descriptions(): array
    {
        return [
            'period after a broken line break' => [
                'SERVICII ADMINISTRARE  CLADIRE  - (ABC) lt;br gt;28/08/2026 27/09/2026',
                'servicii administrare cladire abc', 'SERVICII ADMINISTRARE CLADIRE - (ABC)', '2026-08-28', '2026-09-27',
            ],
            'the next month is the same item' => [
                'SERVICII ADMINISTRARE  CLADIRE  - (ABC) lt;br gt;28/09/2026 27/10/2026',
                'servicii administrare cladire abc', 'SERVICII ADMINISTRARE CLADIRE - (ABC)', '2026-09-28', '2026-10-27',
            ],
            'encoded line break' => [
                'Consum apa rece (ABC) &lt;br&gt;01.03.2026 31.03.2026',
                'consum apa rece abc', 'Consum apa rece (ABC)', '2026-03-01', '2026-03-31',
            ],
            'real tag' => ['Abonament<br/>01-04-2026 - 30-04-2026', 'abonament', 'Abonament', '2026-04-01', '2026-04-30'],
            'range introduced by words' => [
                'Certificate verzi facturate in perioada 01.01.2026-30.06.2026',
                'certificate verzi facturate', 'Certificate verzi facturate', '2026-01-01', '2026-06-30',
            ],
            'month name and year' => ['Abonament lunar septembrie 2026', 'abonament lunar', 'Abonament lunar', '2026-09-01', '2026-09-30'],
            'month introduced by a word' => ['Chirie pentru luna Oct. 2026', 'chirie', 'Chirie', '2026-10-01', '2026-10-31'],
            'numeric month' => ['Servicii contabilitate 09/2026', 'servicii contabilitate', 'Servicii contabilitate', '2026-09-01', '2026-09-30'],
            'iso dates' => ['Hosting 2026-01-01 2026-12-31', 'hosting', 'Hosting', '2026-01-01', '2026-12-31'],
            'one date gives no period' => ['Transport marfa 15.09.2026', 'transport marfa', 'Transport marfa', null, null],
            'diacritics and case do not split an item' => ['Prestație SALUBRIZARE', 'prestatie salubrizare', 'Prestație SALUBRIZARE', null, null],
            'other numbers stay' => ['Hartie A4 500 coli', 'hartie a4 500 coli', 'Hartie A4 500 coli', null, null],
            'a contract number stays' => ['Servicii conform contract 1234 / 05.01.2026', 'servicii conform contract 1234', 'Servicii conform contract 1234', null, null],
            'not a date' => ['Cablu 3/4/50', 'cablu 3 4 50', 'Cablu 3/4/50', null, null],
            'may as a word is not a month' => ['Servicii mai multe 2', 'servicii mai multe 2', 'Servicii mai multe 2', null, null],
            'only a period' => ['01.09.2026 - 30.09.2026', '01 09 2026 30 09 2026', '01.09.2026 - 30.09.2026', '2026-09-01', '2026-09-30'],
            'plain name' => ['Servicii consultanta', 'servicii consultanta', 'Servicii consultanta', null, null],
        ];
    }

    public function testEmptyDescription(): void
    {
        $this->assertSame(['key' => '', 'name' => '', 'periodFrom' => null, 'periodTo' => null], LineItemKey::parse(null));
    }

    public function testHashSeparatesScopeAndUnit(): void
    {
        $key = LineItemKey::parse('Transport 01.09.2026 30.09.2026')['key'];
        $base = LineItemKey::hash('c1', 'in:12345678', 'buc', $key);

        $this->assertSame($base, LineItemKey::hash('c1', 'IN:12345678', 'BUC', LineItemKey::parse('TRANSPORT 01.10.2026 31.10.2026')['key']));
        $this->assertNotSame($base, LineItemKey::hash('c1', 'in:87654321', 'buc', $key));
        $this->assertNotSame($base, LineItemKey::hash('c1', 'in:12345678', 'ora', $key));
        $this->assertNotSame($base, LineItemKey::hash('c2', 'in:12345678', 'buc', $key));
    }

    public function testScope(): void
    {
        $this->assertSame('out', LineItemKey::scope('outgoing', '12345678', null));
        $this->assertSame('in:12345678', LineItemKey::scope('incoming', 'RO12345678', 'uuid'));
        $this->assertSame('in:uuid', LineItemKey::scope('incoming', null, 'uuid'));
        $this->assertSame('in:-', LineItemKey::scope('incoming', '', null));
    }
}
