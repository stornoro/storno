import type { DocumentStatus, DocumentType, InvoiceDirection, ProformaStatus, DeliveryNoteStatus, ReceiptStatus, DeclarationType, DeclarationStatus } from './enums'

// ── Paginated API response ──────────────────────────────────────────
export interface PaginatedResponse<T> {
  data: T[]
  meta: {
    currentPage: number
    lastPage: number
    perPage: number
    total: number
  }
}

// ── Organization ────────────────────────────────────────────────────
export interface UserOrganization {
  id: string
  name: string
  slug: string
  createdAt: string
}

// ── Plan status ─────────────────────────────────────────────────────
export interface PlanFeatures {
  maxCompanies: number
  maxUsersPerOrg: number
  autoSync: boolean
  syncIntervalSeconds: number
  maxInvoicesPerMonth: number
  mobileApp: boolean
  pdfGeneration: boolean
  signatureVerification: boolean
  apiAccess: boolean
  realtimeNotifications: boolean
  paymentLinks: boolean
  emailSending: boolean
  emailTemplates: boolean
  reports: boolean
  recurringInvoices: boolean
  importExport: boolean
  backupRestore: boolean
  bankStatements: boolean
  exchangeRates: boolean
  webhooks: boolean
  selfHostingLicense: boolean
  prioritySupport: boolean
  whiteLabel: boolean
}

export interface PlanStatus {
  plan: 'free' | 'freemium' | 'starter' | 'professional' | 'business' | 'trial'
  expired: boolean
  features: PlanFeatures
  selfHosted: boolean
  communityEdition: boolean
  trialEndsAt?: string
  trialActive?: boolean
  trialDaysLeft?: number
}

// ── User Membership ─────────────────────────────────────────────────
export interface UserMembership {
  id: string
  role: string
  organization: {
    id: string
    name: string
    slug: string
  }
}

// ── User ────────────────────────────────────────────────────────────
export interface User {
  id: string
  email: string
  firstName: string | null
  lastName: string | null
  fullName?: string
  phone: string | null
  locale: string
  timezone: string
  respectQuietHours?: boolean
  roles: string[]
  active: boolean
  emailVerified: boolean
  mfaEnabled?: boolean
  hasPassword?: boolean
  passwordLocked?: boolean
  production: boolean
  createdAt: string
  updatedAt: string | null
  lastConnectedAt: string | null
  preferences?: {
    primaryColor?: string
    neutralColor?: string
    colorMode?: 'light' | 'dark'
  } | null
  organization?: UserOrganization
  plan?: PlanStatus
  memberships?: UserMembership[]
  permissions?: string[]
  currentRole?: string | null
  impersonating?: boolean
  impersonator?: { id: string; email: string; fullName: string }
}

// ── MFA ──────────────────────────────────────────────────────────────
export interface MfaStatus {
  totpEnabled: boolean
  backupCodesRemaining: number
  passkeysCount: number
}

export interface TotpSetupResponse {
  secret: string
  qrCode: string
  otpauthUri: string
}

export interface TotpEnableResponse {
  enabled: boolean
  backupCodes: string[]
}

export interface MfaChallengeResponse {
  mfa_required: true
  mfa_token: string
  mfa_methods: string[]
}

// ── Company ─────────────────────────────────────────────────────────
export interface Company {
  id: string
  name: string
  cif: number
  /** company = CUI with ANAF registry data; individual = an individual person identified by CNP */
  type?: 'company' | 'individual'
  isIndividual?: boolean
  registrationNumber: string | null
  vatPayer: boolean
  vatCode: string | null
  address: string | null
  city: string
  state: string
  country: string
  sector: string | null
  phone: string | null
  email: string | null
  website: string | null
  capitalSocial: string | null
  vatOnCollection: boolean
  oss: boolean
  vatIn: string | null
  eoriCode: string | null
  representative: string | null
  representativeRole: string | null
  caenCode?: string | null
  vatPeriod?: 'monthly' | 'quarterly'
  incomeTaxPeriod?: 'monthly' | 'quarterly'
  hasEmployees?: boolean
  bankName: string | null
  bankAccount: string | null
  bankBic: string | null
  defaultCurrency: string
  syncEnabled: boolean
  lastSyncedAt: string | null
  syncDaysBack: number
  archiveEnabled: boolean
  archiveRetentionYears: number | null
  efacturaDelayHours: number | null
  /** Automatic emails to the client of an overdue issued invoice. */
  overdueRemindersEnabled?: boolean
  /** Always sorted by days and never empty; null subject or body means the built-in text. */
  overdueReminderSteps?: Array<{ days: number, subject: string | null, body: string | null }>
  /** The company uses only the ANAF token bound to it (exclusive link). */
  anafTokenExclusive?: boolean
  enabledModules?: string[] | null
  isReadOnly?: boolean
  deletedAt?: string | null
  hardDeleteAt?: string | null
  stripeConnect?: {
    connected: boolean
    chargesEnabled: boolean
    paymentEnabledByDefault: boolean
  } | null
}

// ── Invoice CRUD Payloads ──────────────────────────────────────────
export interface InvoiceLinePayload {
  description: string
  quantity: string
  unitOfMeasure: string
  unitPrice: string
  vatRate: string
  vatCategoryCode: string
  discount: string
  discountPercent: string
  vatIncluded?: boolean
  productCode?: string | null
  lineNote?: string | null
  buyerAccountingRef?: string | null
  buyerItemIdentification?: string | null
  standardItemIdentification?: string | null
  cpvCode?: string | null
}

export interface CreateInvoicePayload {
  documentSeriesId?: string
  documentType: string
  invoiceTypeCode?: string | null
  clientId?: string
  receiverName?: string
  receiverCif?: string
  parentDocumentId?: string
  issueDate: string
  dueDate?: string
  currency: string
  language?: string
  notes?: string
  paymentTerms?: string
  deliveryLocation?: string
  projectReference?: string
  // Options
  tvaLaIncasare?: boolean
  platitorTva?: boolean
  plataOnline?: boolean
  scheduledEmailAt?: string | null
  // Client balance
  showClientBalance?: boolean
  clientBalanceExisting?: string
  clientBalanceOverdue?: string
  // e-Factura BT fields
  taxPointDate?: string
  taxPointDateCode?: string
  buyerReference?: string
  orderNumber?: string
  contractNumber?: string
  receivingAdviceReference?: string
  despatchAdviceReference?: string
  tenderOrLotReference?: string
  invoicedObjectIdentifier?: string
  buyerAccountingReference?: string
  businessProcessType?: string
  payeeName?: string
  payeeIdentifier?: string
  payeeLegalRegistrationIdentifier?: string
  lines: InvoiceLinePayload[]
}

export interface UpdateInvoicePayload {
  documentSeriesId?: string
  documentType?: string
  invoiceTypeCode?: string | null
  clientId?: string
  receiverName?: string
  receiverCif?: string
  issueDate?: string
  dueDate?: string
  currency?: string
  language?: string
  notes?: string | null
  paymentTerms?: string | null
  deliveryLocation?: string | null
  projectReference?: string | null
  // Options
  tvaLaIncasare?: boolean
  platitorTva?: boolean
  plataOnline?: boolean
  scheduledEmailAt?: string | null
  // Client balance
  showClientBalance?: boolean
  clientBalanceExisting?: string | null
  clientBalanceOverdue?: string | null
  // e-Factura BT fields
  taxPointDate?: string | null
  taxPointDateCode?: string | null
  buyerReference?: string | null
  orderNumber?: string | null
  contractNumber?: string | null
  receivingAdviceReference?: string | null
  despatchAdviceReference?: string | null
  tenderOrLotReference?: string | null
  invoicedObjectIdentifier?: string | null
  buyerAccountingReference?: string | null
  businessProcessType?: string | null
  payeeName?: string | null
  payeeIdentifier?: string | null
  payeeLegalRegistrationIdentifier?: string | null
  lines?: InvoiceLinePayload[]
}

// ── Client ──────────────────────────────────────────────────────────
export interface Client {
  id: string
  type: 'company' | 'individual'
  name: string
  cui: string | null
  cnp: string | null
  vatCode: string | null
  isVatPayer: boolean
  registrationNumber: string | null
  address: string | null
  city: string | null
  county: string | null
  country: string
  postalCode: string | null
  email: string | null
  phone: string | null
  bankName: string | null
  bankAccount: string | null
  defaultPaymentTermDays: number | null
  notes: string | null
  idNumber: string | null
  currency: string | null
  source: string
  lastSyncedAt: string | null
  viesValid: boolean | null
  viesValidatedAt: string | null
  viesName: string | null
  // Partner verification snapshot (ANAF / VIES) and partner rules
  vatStatusCheckedAt: string | null
  vatRegistered: boolean | null
  vatOnCollection: boolean | null
  vatOnCollectionFrom: string | null
  vatOnCollectionTo: string | null
  inactive: boolean | null
  efacturaRegistered: boolean | null
  verificationNotes: string | null
  affiliated: boolean
  /** The automatic overdue payment reminders skip this client. */
  overdueRemindersDisabled?: boolean
  status: 'active' | 'warning' | 'blocked'
  creditLimit: string | null
  createdAt: string
  updatedAt: string | null
  invoiceCount?: number
  invoiceTotal?: number
}

// ── Buyer Snapshot (frozen client details at invoice creation time) ──
export interface BuyerSnapshot {
  type: 'company' | 'individual'
  name: string | null
  cui: string | null
  cnp: string | null
  vatCode: string | null
  isVatPayer: boolean
  registrationNumber: string | null
  address: string | null
  city: string | null
  county: string | null
  country: string
  postalCode: string | null
  email: string | null
  phone: string | null
  bankName: string | null
  bankAccount: string | null
  clientCode: string | null
  einvoiceIdentifiers: Record<string, unknown> | null
}

// ── Product ─────────────────────────────────────────────────────────
export interface Product {
  id: string
  name: string
  code: string | null
  description: string | null
  unitOfMeasure: string
  defaultPrice: string
  currency: string
  vatRate: string
  vatCategoryCode: string
  isService: boolean
  isActive: boolean
  usage: string
  ncCode: string | null
  cpvCode: string | null
  color?: string | null
  sgrAmount?: string | null
  category?: { id: string, name: string, color: string | null } | null
  source: string
  lastSyncedAt: string | null
  createdAt: string
  updatedAt: string | null
}

export interface NcCode {
  cod: string
  denumire: string
}

export interface CpvCode {
  cod: string
  denumire: string
}

// ── Invoice line ────────────────────────────────────────────────────
export interface InvoiceLine {
  id: string
  position: number
  description: string
  quantity: string
  unitOfMeasure: string
  unitPrice: string
  vatRate: string
  vatCategoryCode: string
  vatAmount: string
  lineTotal: string
  discount: string
  discountPercent: string
  vatIncluded?: boolean
  productId?: string | null
  productCode?: string | null
  lineNote?: string | null
  buyerAccountingRef?: string | null
  buyerItemIdentification?: string | null
  standardItemIdentification?: string | null
  cpvCode?: string | null
}

// ── Supplier ────────────────────────────────────────────────────────
export interface Supplier {
  id: string
  name: string
  cif: string | null
  vatCode: string | null
  isVatPayer: boolean
  registrationNumber: string | null
  address: string | null
  city: string | null
  county: string | null
  country: string
  postalCode: string | null
  email: string | null
  phone: string | null
  bankName: string | null
  bankAccount: string | null
  notes: string | null
  source: string
  lastSyncedAt: string | null
  // Partner verification snapshot (ANAF / VIES)
  vatStatusCheckedAt: string | null
  vatRegistered: boolean | null
  vatOnCollection: boolean | null
  vatOnCollectionFrom: string | null
  vatOnCollectionTo: string | null
  inactive: boolean | null
  efacturaRegistered: boolean | null
  verificationNotes: string | null
  viesValid: boolean | null
  affiliated: boolean
  createdAt: string
  updatedAt: string | null
}

// ── Product Category ────────────────────────────────────────────────
export interface ProductCategory {
  id: string
  name: string
  color: string | null
  sortOrder: number
  createdAt?: string
  updatedAt?: string | null
}

// ── Document Series ─────────────────────────────────────────────────
export interface DocumentSeries {
  id: string
  prefix: string
  currentNumber: number
  nextNumber: string
  type: string
  active: boolean
  isDefault: boolean
  source: string
  createdAt: string
  updatedAt: string | null
}

export interface ValidationError {
  message: string
  source: string
  ruleId?: string
  location?: string
}

export interface ValidationResponse {
  valid: boolean
  errors: ValidationError[]
  warnings: string[]
  schematronAvailable: boolean
}

// ── Email Template ──────────────────────────────────────────────────
export interface EmailTemplate {
  id: string
  name: string
  subject: string
  body: string
  isDefault: boolean
  category: 'invoice' | 'delivery_note' | 'receipt'
}

// ── Email Log ───────────────────────────────────────────────────────
export interface EmailLog {
  id: string
  invoiceId: string | null
  invoiceNumber: string | null
  toEmail: string
  ccEmails: string[] | null
  bccEmails: string[] | null
  subject: string
  sentAt: string
  status: string
  templateUsed: string | null
  sentByEmail: string | null
  errorMessage: string | null
  /** Set on emails queued by a bulk send. */
  batchId: string | null
}

export interface BulkEmailResult {
  queued: number
  errors: Array<{ id: string, error: string, code?: string }>
}

// ── VAT Rate ────────────────────────────────────────────────────────
export interface VatRate {
  id: string
  rate: string
  label: string
  categoryCode: string
  isDefault: boolean
  isActive: boolean
  position: number
}

// ── Bank Account ────────────────────────────────────────────────────
export interface BankAccount {
  id: string
  iban: string | null
  bankName: string | null
  currency: string
  isDefault: boolean
  showOnInvoice: boolean
  source: string
  type: 'bank' | 'cash'
  openingBalance: string | null
  openingBalanceDate: string | null
  createdAt: string
  updatedAt: string | null
}

export interface CashRegisterBalance {
  configured: boolean
  cashAccountId?: string
  currency?: string
  openingBalance?: string
  openingBalanceDate?: string
  cashReceipts?: string
  cashPayments?: string
  currentBalance?: string
}

export interface CashRegisterEntry {
  kind: 'receipt' | 'payment' | 'movement'
  movementId?: string
  documentNumber: string
  documentType: 'chitanta' | 'plata' | 'depunere' | 'ridicare' | 'altele'
  description: string
  in: string
  out: string
  balanceAfter: string
  sourceId: string
}

export interface CashMovement {
  id: string
  movementDate: string
  kind: 'deposit' | 'withdrawal' | 'other'
  direction: 'in' | 'out'
  amount: string
  currency: string
  description: string | null
  documentNumber: string | null
  createdAt: string
}

export interface CashRegisterDay {
  date: string
  opening: string
  totalIn: string
  totalOut: string
  closing: string
  entries: CashRegisterEntry[]
}

export interface CashRegisterLedger {
  configured: boolean
  currency?: string
  openingBalanceDate?: string
  from?: string
  to?: string
  days: CashRegisterDay[]
}

// ── Invoice Attachment ──────────────────────────────────────────────
export interface InvoiceAttachment {
  id: string
  filename: string
  mimeType: string | null
  description: string | null
  size: number | null
}

// ── Payment ─────────────────────────────────────────────────────────
export interface Payment {
  id: string
  amount: string
  currency: string
  paymentDate: string
  paymentMethod: string
  reference: string | null
  notes: string | null
  isReconciled: boolean
  createdAt: string
  /** The chitanță issued for this (cash) payment, if any */
  receiptNumber?: string | null
  receiptDate?: string | null
  receiptSeriesId?: string | null
  receiptIssuedAt?: string | null
}

// ── Invoice ─────────────────────────────────────────────────────────
export interface Invoice {
  id: string
  documentType: DocumentType
  status: DocumentStatus
  direction: InvoiceDirection | null
  number: string
  senderCif: string | null
  receiverCif: string | null
  senderName: string | null
  receiverName: string | null
  clientName: string | null
  subtotal: string
  vatTotal: string
  total: string
  discount: string
  currency: string
  issueDate: string
  dueDate: string | null
  notes: string | null
  paymentTerms: string | null
  exchangeRate: string | null
  language: string
  anafMessageId: string | null
  anafUploadId: string | null
  anafDownloadId: string | null
  anafStatus: string | null
  syncedAt: string | null
  // New fields
  isDuplicate: boolean
  isLateSubmission: boolean
  amountPaid: string
  balance: string
  paidAt: string | null
  paymentMethod: string | null
  payments?: Payment[]
  parentDocumentId: string | null
  cancelledAt: string | null
  cancellationReason: string | null
  invoiceTypeCode: string | null
  scheduledSendAt: string | null
  scheduledEmailAt: string | null
  /** Automatic overdue reminders are switched off for this invoice. */
  overdueRemindersDisabled?: boolean
  /** Days after the due date of the last reminder sent. */
  lastOverdueReminderDays?: number | null
  lastOverdueReminderAt?: string | null
  deliveryLocation: string | null
  projectReference: string | null
  // Options
  tvaLaIncasare: boolean
  platitorTva: boolean
  plataOnline: boolean
  // Client balance
  showClientBalance: boolean
  clientBalanceExisting: string | null
  clientBalanceOverdue: string | null
  // e-Factura BT fields
  taxPointDate: string | null
  taxPointDateCode: string | null
  buyerReference: string | null
  orderNumber: string | null
  contractNumber: string | null
  receivingAdviceReference: string | null
  despatchAdviceReference: string | null
  tenderOrLotReference: string | null
  invoicedObjectIdentifier: string | null
  buyerAccountingReference: string | null
  businessProcessType: string | null
  payeeName: string | null
  payeeIdentifier: string | null
  payeeLegalRegistrationIdentifier: string | null
  payeeBankAccount: string | null
  payeeBankName: string | null
  buyerSnapshot: BuyerSnapshot | null
  lines: InvoiceLine[]
  client: Client | null
  supplier: Supplier | null
  documentSeries: DocumentSeries | null
  attachments: InvoiceAttachment[]
  createdAt: string
  updatedAt: string | null
}

// ── e-Factura Message ───────────────────────────────────────────────
export interface EFacturaMessage {
  id: string
  anafMessageId: string
  messageType: string
  cif: string
  details: string | null
  uploadId: string | null
  status: string
  errorMessage: string | null
  invoice: { id: string, number: string } | null
  createdAt: string
}

// ── SPV inbox (ANAF messages archive) ──────────────────────────────
export type SpvDocumentCategory = 'somatie' | 'decizie' | 'notificare' | 'adresa' | 'analiza_risc' | 'recipisa' | 'declaratie' | 'certificat' | 'raspuns' | 'plata' | 'extras_cont' | 'ajutor_stat' | 'facturi_arhiva' | 'tezaur' | 'registru' | 'altele'
export type SpvDocumentSeverity = 'critical' | 'high' | 'normal' | 'low'

export interface SpvDocument {
  id: string
  anafMessageId: string
  messageType: string
  category: SpvDocumentCategory
  categoryLabel: string
  severity: SpvDocumentSeverity
  cif: string | null
  details: string | null
  idSolicitare?: string | null
  summary: string | null
  summaryEn: string | null
  anafCreatedAt: string | null
  fileName: string | null
  fileSize: number | null
  downloadedAt: string | null
  downloadError?: string | null
  readAt: string | null
  read: boolean
  hasPdf: boolean
  purgedAt: string | null
  createdAt: string
  dosarId?: string | null
}

export interface SpvDocumentStats {
  total: number
  unread: number
  pendingPdf: number
  byCategory: Record<string, number>
  bySeverity: Record<string, number>
  categories: Array<{ value: SpvDocumentCategory; label: string }>
  severities: SpvDocumentSeverity[]
  lastSyncedAt: string | null
}

export type SpvRequestStatus = 'pending' | 'requested' | 'answered' | 'error'

// ── Dosare (case files) ─────────────────────────────────────────────
export type DosarType = 'rental_contract' | 'annual_return' | 'periodic' | 'fiscal_status' | 'generic'
export type DosarStatus = 'active' | 'attention' | 'closed'

export interface Dosar {
  id: string
  companyId: string
  type: DosarType
  title: string
  subject: Record<string, any>
  status: DosarStatus
  nextStep: string | null
  deadlineAt: string | null
  deadlineLabel: string | null
  daysToDeadline: number | null
  notes?: string | null
  /** the other party as a client / supplier of the company, linked by hand or found by CUI/CNP */
  client?: { id: string, name: string | null } | null
  supplier?: { id: string, name: string | null } | null
  createdAt: string
  updatedAt: string
}

export interface AnafFormVersionRow {
  form: string
  storno: boolean
  versionJ: string
  versionP: string
  previousJ: string | null
  previousP: string | null
  changedAt: string | null
  firstSeenAt: string
  localJ: string | null
  localP: string | null
  localOutdated: boolean
  historyUrl: string | null
}

export interface AnafFormVersions {
  checkedAt: string | null
  forms: AnafFormVersionRow[]
  changedRecently: string[]
  localOutdated: string[]
}

export type RelatedType = 'client' | 'supplier' | 'invoice' | 'recurring_invoice' | 'declaration' | 'spv_document' | 'spv_request' | 'dosar'

export interface RelatedItem {
  type: RelatedType
  id: string
  title: string | null
  subtitle: string | null
  status: string | null
  date: string | null
  href: string | null
  direction?: string | null
  balance?: number
}

export interface RelatedResponse {
  source: RelatedItem
  groups: Partial<Record<'dosare' | 'clients' | 'suppliers' | 'invoices' | 'recurringInvoices' | 'declarations' | 'spvRequests' | 'spvDocuments', RelatedItem[]>>
}

export interface DosarCounts {
  declarations: number
  requests: number
  documents: number
}

export interface DosarTimelineEvent {
  date: string
  kind: 'declaration' | 'request' | 'document'
  id: string
  title: string
  status: string
}

export interface DosarFile {
  id: string
  kind: 'contract' | 'act_aditional' | 'incetare' | 'declaratie' | 'altele'
  name: string
  size: number
  mime: string
  createdAt: string
}

export interface DosarDetail {
  dosar: Dosar
  counts: DosarCounts
  declarations: TaxDeclaration[]
  requests: SpvRequest[]
  documents: SpvDocument[]
  files: DosarFile[]
  timeline: DosarTimelineEvent[]
}

/** One deadline of the fiscal calendar (GET /fiscal-calendar). */
export interface FiscalCalendarItem {
  code: string
  label: string
  dueDate: string
  nominalDueDate: string
  daysLeft: number
  period: { year: number, month?: number, quarter?: number, from: string, to: string }
  dosarId?: string
  dosarTitle?: string
  appliesBecause: string
  declarationType: string | null
  status: 'due' | 'overdue' | 'filed'
  company?: { id: string, name: string | null, cif: number, isIndividual: boolean }
}

export interface FiscalCalendarResponse {
  data: FiscalCalendarItem[]
  from: string
  days: number
  counts: { due: number, overdue: number, filed: number }
  company?: { id: string, name: string | null, cif: number, isIndividual: boolean }
  companies?: Array<{ id: string, name: string | null, cif: number, isIndividual: boolean, counts: { due: number, overdue: number, filed: number } }>
}

export interface DosarActionItem {
  kind: 'dosar' | 'deadline' | 'expiry' | 'declaration' | 'request' | 'document'
  id: string
  title: string
  subtitle: string
  dosarId: string | null
  dosarTitle: string | null
  date: string | null
  severity: 'critical' | 'high' | 'normal' | 'low'
}

export interface DosarProperty {
  dosarId: string
  title: string
  adresa: string | null
  chirias: string | null
  chirie: number
  moneda: string
  deLa: string | null
  panaLa: string | null
  active: boolean
  expiresInDays: number | null
  status: DosarStatus
  declarations: number
}

export interface DosarStats {
  properties: DosarProperty[]
  activeContracts: number
  expiringWithin60Days: number
  monthlyRent: Record<string, number>
  expectedGrossByYear: Record<string, Record<string, number>>
  declaredByIncomeYear: Record<string, { venitBrut: number, status: string, declarationId: string }>
  invoicedByYear: Record<string, Record<string, number>>
  landlordIsCompany: boolean
}

export interface RegistryContract {
  numar: string | null
  data: string | null
  chirias: string | null
  adresa: string | null
  chirie: number | null
  moneda: string | null
  deLa: string | null
  panaLa: string | null
  dataIncetare: string | null
  lastIndex: string | null
  lastDataInregistrare: string | null
  stare: 'activ' | 'expirat' | 'incetat'
  existingDosarId: string | null
  existingDosarTitle: string | null
  filings: Array<{ index: string | null, data: string | null, tipDepunere: string | null, operatie: string | null }>
}

export interface RegistryProposals {
  source: { kind: 'spv' | 'upload', documentId?: string, date?: string, name?: string } | null
  locator: { cif: string | null, nume: string | null, adresa: string | null }
  rows: number
  contracts: RegistryContract[]
  missing: number
}

export interface DosarBillingInvoice {
  id: string
  number: string | null
  issueDate: string | null
  dueDate?: string | null
  total: number
  amountPaid: number
  balance: number
  currency: string
  status: string
  paymentState?: 'paid' | 'partial' | 'unpaid' | 'overdue'
  daysOverdue?: number
}

export interface DosarBilling {
  tenant: { cif: string, name: string | null, clientIds: string[], supplierIds: string[] }
  recurring: Array<{ id: string, active: boolean, frequency: string, day: number, total: number, currency: string, nextIssuanceDate: string | null, lastIssuedAt: string | null, lastInvoiceNumber: string | null, reference: string | null }>
  issued: DosarBillingInvoice[]
  totals: { invoiced: Record<string, number>, paid: Record<string, number>, unpaid: Record<string, number>, overdue: Record<string, number> }
  received: DosarBillingInvoice[]
  receivedTotals: Record<string, number>
  compensation: { investitieEstimata: number | null, plafon: number | null, moneda: string, compensareDeLa: string | null, lucrariFacturateDeChirias: Record<string, number>, chirieFacturataDeLaInceput: Record<string, number>, chiriePlatitaDeChirias: Record<string, number>, note: string } | null
}

export interface DosarActions {
  todo: DosarActionItem[]
  inProgress: DosarActionItem[]
  answers: DosarActionItem[]
}

export interface SpvRequest {
  id: string
  requestType: string
  params: Record<string, string>
  anafRequestId: string | null
  title: string | null
  status: SpvRequestStatus
  errorMessage: string | null
  createdAt: string
  answeredAt: string | null
  answerDocumentId: string | null
  requestedByName: string | null
  dosarId?: string | null
}

export interface SpvRequestType {
  type: string
  group: 'rapoarte' | 'documente' | 'declaratii' | 'decizii'
  label: string
  params: string[]
  optional: string[]
  since: number | null
  note: string | null
  wsSupported: boolean
  /** who the SPV form offers the type to: a CNP (13 digits) sees a different list than a CUI */
  audience?: 'cnp' | 'cui' | 'both'
}

// ── VAT Report ──────────────────────────────────────────────────────
export interface VatBucket {
  taxableBase: string
  vatAmount: string
}

export interface VatTotalBucket {
  taxableBase: string
  vatAmount: string
  total: string
}

export interface VatReportFilters {
  direction: 'outgoing' | 'incoming' | null
  clientId: string | null
  supplierId: string | null
  currency: string | null
  vatRate: string | null
  documentType: 'invoice' | 'credit_note' | null
  finalOnly: boolean
}

export interface VatReport {
  period: string
  from: string
  to: string
  filters: VatReportFilters
  currencies: string[]
  /** The company's configured rates legal in the period plus the rates in use, highest first ("21.00"). */
  availableVatRates: string[]
  outgoing: Record<string, VatBucket>
  incoming: Record<string, VatBucket>
  totals: {
    outgoing: VatTotalBucket
    incoming: VatTotalBucket
  }
  netVat: string
  invoiceCount: {
    outgoing: number
    incoming: number
  }
}

// ── VAT OSS (One Stop Shop) quarterly report ─────────────────────────
export interface VatOssRateRow {
  vatRate: string
  currency: string
  taxableBase: string
  vatAmount: string
  taxableBaseEur: string | null
  vatAmountEur: string | null
}

export interface VatOssCountry {
  country: string
  rates: VatOssRateRow[]
  taxableBaseEur: string | null
  vatAmountEur: string | null
  invoiceCount: number
}

export interface VatOssReport {
  period: string
  year: number
  quarter: number
  from: string
  to: string
  ossEnabled: boolean
  currency: 'EUR'
  exchange: {
    date: string | null
    rates: Record<string, { eurPerUnit: string, unitsPerEur: string }>
    missing: string[]
    source: string
  }
  countries: VatOssCountry[]
  totals: {
    taxableBaseEur: string | null
    vatAmountEur: string | null
    invoiceCount: number
    complete: boolean
  }
  payment: {
    iban: string
    bic: string
    bank: string
    beneficiary: string
    beneficiaryCif: string
    currency: string
    dueDate: string
    reference: string
  }
}

// ── Sales Analysis Report ────────────────────────────────────────────
export interface SalesKpiAnnualTotal {
  amount: string
  year: number
  prevAmount: string
  prevYear: number
}

export interface SalesKpiPeriodBlock {
  subtotal: string
  vatTotal: string
  total: string
  count: number
}

/** Payments received in the period: count is the invoices they settle, paymentCount the payments. */
export interface SalesKpiCollectedBlock extends SalesKpiPeriodBlock {
  paymentCount: number
}

export interface SalesKpiSummary {
  annualTotal: SalesKpiAnnualTotal
  periodInvoiced: SalesKpiPeriodBlock
  periodCollected: SalesKpiCollectedBlock
  periodOutstanding: SalesKpiPeriodBlock
}

export interface MonthlyRevenueItem {
  month: string
  invoiced: string
  collected: string
}

export interface SalesRecentInvoice {
  id: string
  number: string
  issueDate: string
  clientName: string | null
  total: string
  currency: string
  status: string
  paidAt: string | null
}

export interface TopClientItem {
  clientId: string | null
  clientName: string | null
  total: string
  count: number
}

export interface TopProductItem {
  description: string
  productCode: string | null
  total: string
  quantity: string
}

export interface SalesAnalysisReport {
  currency?: string
  period: { dateFrom: string; dateTo: string }
  kpiSummary: SalesKpiSummary
  monthlyRevenue: MonthlyRevenueItem[]
  recentInvoices: SalesRecentInvoice[]
  topClients: TopClientItem[]
  topProducts: TopProductItem[]
}

// ── ANAF Token ──────────────────────────────────────────────────────
export interface AnafToken {
  id: string
  label: string | null
  expiresAt: string | null
  isExpired: boolean
  lastUsedAt: string | null
  createdAt: string | null
  validatedCifs: number[]
  /** Bound to one company by an exclusive link and used for it alone. */
  exclusive?: boolean
}

export interface AnafTokenLink {
  linkToken: string
  linkUrl?: string
  companyId?: string | null
  exclusive?: boolean
  expiresAt: string
}

export interface AnafTokenLinkStatus {
  expired: boolean
  used: boolean
  completed: boolean
  createdAt: string
  expiresAt: string
}

export interface AnafStatus {
  connected: boolean
  hasToken: boolean
  tokenCount: number
  nearestExpiry?: string | null
  hasExpiredTokens?: boolean
}

// ── ANAF Agent ──────────────────────────────────────────────────────
export interface AgentMonitorEntry {
  companyId: string
  organizationId: string | null
  cif: string
  name: string
  certificateId: string
  intervalHours: number
  enabled: boolean
  apiBase: string
  apiTokenId: string | null
  createdAt: string
  lastRunAt: string | null
  lastSuccessAt: string | null
  lastResult: { listed?: number; created?: number; downloaded?: number; failed?: number } | null
  lastError: string | null
  consecutiveFailures: number
  nextRunAt: string | null
  running: boolean
  hasPin: boolean
  hasApiKey: boolean
  secretStore: string
}

export interface AgentCertificate {
  id: string
  subject: string
  issuer: string
  notAfter: string | null
  source: 'keychain' | 'windows-store' | 'pkcs11'
  /** The agent keeps this certificate's PIN in the OS secure store (agent ≥ 1.7.8). */
  pinStored?: boolean
  /** token = PIN required; cloud = the vendor app approves each operation, no PIN; software = no PIN (agent ≥ 1.8.0). */
  kind?: 'token' | 'cloud' | 'software'
  /** Windows key provider (CSP/KSP) holding the key, when known. */
  provider?: string
}

export interface AnafProxyRequest {
  url: string
  method: string
  headers: Record<string, string>
  body: string
  certificateId: string
  pin?: string
}

export interface AnafProxyResponse {
  index?: number
  statusCode: number
  headers: Record<string, string>
  body: string
  bodyEncoding?: 'text' | 'base64'
}

// ── Sync status ─────────────────────────────────────────────────────
export interface SyncStatus {
  companyId: string
  companyName: string
  syncEnabled: boolean
  lastSyncedAt: string | null
  syncDaysBack: number
  invoicesSynced: number
  clientsSynced: number
  productsSynced: number
  isRunning: boolean
  lastError: string | null
}

// ── Team Member ────────────────────────────────────────────────────
export interface TeamMemberUser {
  id: string
  email: string
  firstName: string | null
  lastName: string | null
  lastConnectedAt: string | null
}

export interface TeamMemberCompany {
  id: string
  name: string
  cif: number
}

export interface TeamMember {
  id: string
  user: TeamMemberUser
  role: string
  isActive: boolean
  joinedAt: string
  allowedCompanies: TeamMemberCompany[]
  companyAccessRestricted?: boolean
  isCurrentUser: boolean
  isSuperAdmin: boolean
  permissions: string[]
  hasCustomPermissions: boolean
}

export interface PermissionsReference {
  permissions: Record<string, string[]>
  roleDefaults: Record<string, string[]>
}

export interface TeamMeta {
  canManage: boolean
  maxUsers: number
  currentCount: number
}

// ── Invitation ─────────────────────────────────────────────────────
export interface Invitation {
  id: string
  email: string
  role: string
  status: string
  createdAt: string
  expiresAt: string
  invitedBy: {
    id: string
    firstName: string
    lastName: string
  }
  allowedCompanies: { id: string; name: string; cif: number }[]
}

export interface InvitationDetails {
  email: string
  organizationName: string
  role: string
  expiresAt: string
  hasAccount: boolean
}

// ── Proforma Invoice Line ──────────────────────────────────────────
export interface ProformaInvoiceLine {
  id: string
  position: number
  description: string
  quantity: string
  unitOfMeasure: string
  unitPrice: string
  vatRate: string
  vatCategoryCode: string
  vatAmount: string
  lineTotal: string
  discount: string
  discountPercent: string
  vatIncluded?: boolean
}

// ── Proforma Invoice ──────────────────────────────────────────────
export interface ProformaInvoice {
  id: string
  number: string
  status: ProformaStatus
  currency: string
  exchangeRate?: string | null
  language: string
  issueDate: string
  dueDate: string | null
  validUntil: string | null
  subtotal: string
  vatTotal: string
  total: string
  discount: string
  notes: string | null
  paymentTerms: string | null
  invoiceTypeCode: string | null
  deliveryLocation: string | null
  projectReference: string | null
  client: Client | null
  documentSeries: DocumentSeries | null
  convertedInvoice: { id: string; number: string; status: string } | null
  sentAt: string | null
  acceptedAt: string | null
  rejectedAt: string | null
  cancelledAt: string | null
  expiredAt: string | null
  lines: ProformaInvoiceLine[]
  clientName: string | null
  createdAt: string
  updatedAt: string | null
}

export interface CreateProformaPayload {
  documentSeriesId?: string
  clientId?: string
  issueDate: string
  dueDate?: string
  validUntil?: string
  currency: string
  language?: string
  notes?: string
  paymentTerms?: string
  invoiceTypeCode?: string | null
  deliveryLocation?: string
  projectReference?: string
  lines: InvoiceLinePayload[]
}

export interface UpdateProformaPayload {
  clientId?: string
  issueDate?: string
  dueDate?: string
  validUntil?: string
  currency?: string
  language?: string
  notes?: string | null
  paymentTerms?: string | null
  invoiceTypeCode?: string | null
  deliveryLocation?: string | null
  projectReference?: string | null
  lines?: InvoiceLinePayload[]
}

// ── Delivery Note Line ───────────────────────────────────────────────
export interface DeliveryNoteLine {
  id: string
  position: number
  description: string
  quantity: string
  unitOfMeasure: string
  unitPrice: string
  vatRate: string
  vatCategoryCode: string
  vatAmount: string
  lineTotal: string
  discount: string
  discountPercent: string
  vatIncluded?: boolean
  tariffCode?: string | null
  purposeCode?: number | null
  unitOfMeasureCode?: string | null
  netWeight?: string | null
  grossWeight?: string | null
  valueWithoutVat?: string | null
}

// ── Delivery Note ───────────────────────────────────────────────────
export interface DeliveryNote {
  id: string
  number: string
  status: DeliveryNoteStatus
  currency: string
  issueDate: string
  dueDate: string | null
  subtotal: string
  vatTotal: string
  total: string
  discount: string
  notes: string | null
  mentions: string | null
  internalNote: string | null
  deliveryLocation: string | null
  projectReference: string | null
  issuerName: string | null
  issuerId: string | null
  salesAgent: string | null
  deputyName: string | null
  deputyIdentityCard: string | null
  deputyAuto: string | null
  exchangeRate: string | null
  skipEtransport?: boolean
  // e-Transport fields
  etransportOperationType?: number | null
  etransportVehicleNumber?: string | null
  etransportTrailer1?: string | null
  etransportTrailer2?: string | null
  etransportTransporterCountry?: string | null
  etransportTransporterCode?: string | null
  etransportTransporterName?: string | null
  etransportTransportDate?: string | null
  etransportStartCounty?: number | null
  etransportStartLocality?: string | null
  etransportStartStreet?: string | null
  etransportStartNumber?: string | null
  etransportStartOtherInfo?: string | null
  etransportStartPostalCode?: string | null
  etransportEndCounty?: number | null
  etransportEndLocality?: string | null
  etransportEndStreet?: string | null
  etransportEndNumber?: string | null
  etransportEndOtherInfo?: string | null
  etransportEndPostalCode?: string | null
  etransportUit?: string | null
  etransportStatus?: string | null
  etransportErrorMessage?: string | null
  etransportSubmittedAt?: string | null
  client: Client | null
  documentSeries: DocumentSeries | null
  convertedInvoice: { id: string; number: string; status: string } | null
  issuedAt: string | null
  cancelledAt: string | null
  lines: DeliveryNoteLine[]
  clientName: string | null
  createdAt: string
  updatedAt: string | null
}

export interface DeliveryNoteLinePayload extends InvoiceLinePayload {
  tariffCode?: string | null
  purposeCode?: number | null
  unitOfMeasureCode?: string | null
  netWeight?: string | null
  grossWeight?: string | null
  valueWithoutVat?: string | null
}

export interface CreateDeliveryNotePayload {
  documentSeriesId?: string
  clientId?: string
  issueDate: string
  dueDate?: string
  currency: string
  notes?: string
  mentions?: string
  internalNote?: string
  deliveryLocation?: string
  projectReference?: string
  issuerName?: string
  issuerId?: string
  salesAgent?: string
  deputyName?: string
  deputyIdentityCard?: string
  deputyAuto?: string
  skipEtransport?: boolean
  etransportOperationType?: number | null
  etransportVehicleNumber?: string | null
  etransportTrailer1?: string | null
  etransportTrailer2?: string | null
  etransportTransporterCountry?: string | null
  etransportTransporterCode?: string | null
  etransportTransporterName?: string | null
  etransportTransportDate?: string | null
  etransportStartCounty?: number | null
  etransportStartLocality?: string | null
  etransportStartStreet?: string | null
  etransportStartNumber?: string | null
  etransportStartOtherInfo?: string | null
  etransportStartPostalCode?: string | null
  etransportEndCounty?: number | null
  etransportEndLocality?: string | null
  etransportEndStreet?: string | null
  etransportEndNumber?: string | null
  etransportEndOtherInfo?: string | null
  etransportEndPostalCode?: string | null
  lines: DeliveryNoteLinePayload[]
}

export interface UpdateDeliveryNotePayload {
  clientId?: string
  issueDate?: string
  dueDate?: string
  currency?: string
  notes?: string | null
  mentions?: string | null
  internalNote?: string | null
  deliveryLocation?: string | null
  projectReference?: string | null
  issuerName?: string | null
  issuerId?: string | null
  salesAgent?: string | null
  deputyName?: string | null
  deputyIdentityCard?: string | null
  deputyAuto?: string | null
  skipEtransport?: boolean
  etransportOperationType?: number | null
  etransportVehicleNumber?: string | null
  etransportTrailer1?: string | null
  etransportTrailer2?: string | null
  etransportTransporterCountry?: string | null
  etransportTransporterCode?: string | null
  etransportTransporterName?: string | null
  etransportTransportDate?: string | null
  etransportStartCounty?: number | null
  etransportStartLocality?: string | null
  etransportStartStreet?: string | null
  etransportStartNumber?: string | null
  etransportStartOtherInfo?: string | null
  etransportStartPostalCode?: string | null
  etransportEndCounty?: number | null
  etransportEndLocality?: string | null
  etransportEndStreet?: string | null
  etransportEndNumber?: string | null
  etransportEndOtherInfo?: string | null
  etransportEndPostalCode?: string | null
  lines?: DeliveryNoteLinePayload[]
}

// ── Receipt Line ────────────────────────────────────────────────────
export interface ReceiptLine {
  id: string
  position: number
  description: string
  quantity: string
  unitOfMeasure: string
  unitPrice: string
  vatRate: string
  vatCategoryCode: string
  vatAmount: string
  lineTotal: string
  discount: string
  discountPercent: string
  vatIncluded?: boolean
}

// ── Receipt ─────────────────────────────────────────────────────────
export interface Receipt {
  id: string
  number: string
  status: ReceiptStatus
  currency: string
  issueDate: string
  subtotal: string
  vatTotal: string
  total: string
  discount: string
  notes: string | null
  mentions: string | null
  internalNote: string | null
  projectReference: string | null
  issuerName: string | null
  issuerId: string | null
  salesAgent: string | null
  exchangeRate: string | null
  paymentMethod: string | null
  cashPayment: string | null
  cardPayment: string | null
  otherPayment: string | null
  cashRegisterName: string | null
  fiscalNumber: string | null
  customerName: string | null
  customerCif: string | null
  client: Client | null
  documentSeries: DocumentSeries | null
  convertedInvoice: { id: string; number: string; status: string } | null
  issuedAt: string | null
  cancelledAt: string | null
  lines: ReceiptLine[]
  clientName: string | null
  createdAt: string
  updatedAt: string | null
}

export interface CreateReceiptPayload {
  documentSeriesId?: string
  clientId?: string
  issueDate: string
  currency: string
  notes?: string
  mentions?: string
  internalNote?: string
  projectReference?: string
  issuerName?: string
  issuerId?: string
  salesAgent?: string
  paymentMethod?: string
  cashPayment?: string
  cardPayment?: string
  otherPayment?: string
  cashRegisterName?: string
  fiscalNumber?: string
  customerName?: string
  customerCif?: string
  lines: InvoiceLinePayload[]
}

export interface UpdateReceiptPayload {
  clientId?: string
  issueDate?: string
  currency?: string
  notes?: string | null
  mentions?: string | null
  internalNote?: string | null
  projectReference?: string | null
  issuerName?: string | null
  issuerId?: string | null
  salesAgent?: string | null
  paymentMethod?: string | null
  cashPayment?: string | null
  cardPayment?: string | null
  otherPayment?: string | null
  cashRegisterName?: string | null
  fiscalNumber?: string | null
  customerName?: string | null
  customerCif?: string | null
  lines?: InvoiceLinePayload[]
}

// ── Dashboard stats ─────────────────────────────────────────────────
// ── Recurring Invoice Line ─────────────────────────────────────────
export interface RecurringInvoiceLine {
  id: string
  position: number
  description: string
  quantity: string
  unitOfMeasure: string
  unitPrice: string
  vatRate: string
  vatCategoryCode: string
  vatAmount: string
  lineTotal: string
  discount: string
  discountPercent: string
  vatIncluded?: boolean
  referenceCurrency: string | null
  markupPercent: string | null
  priceRule: string
  priceExpression: string | null
  productId: string | null
  productCode: string | null
  productName: string | null
}

// ── Recurring Invoice ─────────────────────────────────────────────
export interface RecurringInvoice {
  id: string
  reference: string | null
  isActive: boolean
  documentType: string
  currency: string
  invoiceTypeCode: string | null
  dueDateType: string | null
  dueDateDays: number | null
  dueDateFixedDay: number | null
  frequency: string
  frequencyDay: number
  frequencyMonth: number | null
  nextIssuanceDate: string
  stopDate: string | null
  lastIssuedAt: string | null
  lastInvoiceNumber: string | null
  lastInvoiceId: string | null
  lastDocumentType: string | null
  notes: string | null
  paymentTerms: string | null
  autoEmailEnabled: boolean
  autoEmailTime: string | null
  autoEmailDayOffset: number
  penaltyEnabled: boolean
  penaltyPercentPerDay: string | null
  penaltyGraceDays: number | null
  balance: string | null
  balanceStep: string | null
  subtotal: string
  vatTotal: string
  total: string
  estimatedSubtotal: string | null
  estimatedVatTotal: string | null
  estimatedTotal: string | null
  receiverName: string | null
  receiverCif: string | null
  clientName: string | null
  client: Client | null
  documentSeries: DocumentSeries | null
  lines: RecurringInvoiceLine[]
  createdAt: string
  updatedAt: string | null
}

export interface RecurringInvoiceLinePayload {
  description: string
  quantity: string
  unitOfMeasure: string
  unitPrice: string
  vatRate: string
  vatCategoryCode: string
  discount: string
  discountPercent: string
  vatIncluded?: boolean
  referenceCurrency?: string | null
  markupPercent?: string | null
  priceRule?: string
  priceExpression?: string | null
  productId?: string | null
  productCode?: string | null
}

export interface CreateRecurringInvoicePayload {
  reference?: string | null
  documentType?: string
  currency?: string
  invoiceTypeCode?: string | null
  clientId?: string | null
  receiverName?: string
  receiverCif?: string
  documentSeriesId?: string | null
  dueDateType?: string | null
  dueDateDays?: number | null
  dueDateFixedDay?: number | null
  frequency: string
  frequencyDay: number
  frequencyMonth?: number | null
  nextIssuanceDate: string
  stopDate?: string | null
  notes?: string | null
  paymentTerms?: string | null
  autoEmailEnabled?: boolean
  autoEmailTime?: string | null
  autoEmailDayOffset?: number
  penaltyEnabled?: boolean
  penaltyPercentPerDay?: string | null
  penaltyGraceDays?: number | null
  balance?: string | null
  balanceStep?: string | null
  lines: RecurringInvoiceLinePayload[]
}

export interface UpdateRecurringInvoicePayload {
  reference?: string | null
  documentType?: string
  currency?: string
  invoiceTypeCode?: string | null
  clientId?: string | null
  receiverName?: string
  receiverCif?: string
  dueDateType?: string | null
  dueDateDays?: number | null
  dueDateFixedDay?: number | null
  frequency?: string
  frequencyDay?: number
  frequencyMonth?: number | null
  nextIssuanceDate?: string
  stopDate?: string | null
  notes?: string | null
  paymentTerms?: string | null
  autoEmailEnabled?: boolean
  autoEmailTime?: string | null
  autoEmailDayOffset?: number
  penaltyEnabled?: boolean
  penaltyPercentPerDay?: string | null
  penaltyGraceDays?: number | null
  lines?: RecurringInvoiceLinePayload[]
}

// ── Dashboard stats ─────────────────────────────────────────────────
export interface PaymentSummary {
  outstandingCount: number
  outstandingAmount: string
  overdueCount: number
  overdueAmount: string
}

export interface DashboardStats {
  totalInvoices: number
  totalClients: number
  totalProducts: number
  totalRevenue: string
  totalExpenses: string
  invoicesByStatus: Record<DocumentStatus, number>
  invoicesByDirection: Record<InvoiceDirection, number>
  recentInvoices: Invoice[]
  monthlyTotals: {
    month: string
    incoming: string
    outgoing: string
  }[]
  payments?: PaymentSummary
}

// ── OAuth2 Client ──────────────────────────────────────────────
export interface OAuth2Client {
  id: string
  name: string
  description: string | null
  clientId: string
  clientSecretPrefix: string | null
  clientType: 'confidential' | 'public'
  redirectUris: string[]
  scopes: string[]
  websiteUrl: string | null
  logoUrl: string | null
  isActive: boolean
  revokedAt: string | null
  createdAt: string
}

export interface OAuth2ClientWithSecret extends OAuth2Client {
  clientSecret: string
}

// ── API Key ────────────────────────────────────────────────────
export interface ApiKey {
  id: string
  name: string
  token?: string
  tokenPrefix: string
  scopes: string[]
  lastUsedAt: string | null
  expireAt: string | null
  revokedAt: string | null
  createdAt: string
}

export interface ApiKeyScope {
  value: string
  label: string
  category: string
}

// ── Webhook ────────────────────────────────────────────────────
export interface WebhookEvent {
  event: string
  category: string
  description: string
}

export interface WebhookEndpoint {
  id: string
  url: string
  description: string | null
  events: string[]
  secret: string
  isActive: boolean
  createdAt: string
  updatedAt: string | null
}

// ── License Key ────────────────────────────────────────────────
export interface LicenseKey {
  id: string
  licenseKey: string
  instanceName: string | null
  instanceUrl: string | null
  active: boolean
  lastValidatedAt: string | null
  activatedAt: string | null
  createdAt: string
  instanceMetrics: {
    orgCount: number
    userCount: number
    companyCount: number
    invoicesThisMonth: number
  } | null
  lastViolations: string[] | null
}

/** Signed licence token from POST /v1/licensing/keys/{id}/jwt, checked offline by the instance. */
export interface LicenseJwt {
  jwt: string
  expiresAt: string
  plan: string
}

export interface WebhookDelivery {
  id: string
  eventType: string
  status: 'pending' | 'success' | 'failed' | 'retrying'
  payload?: Record<string, unknown>
  responseStatusCode: number | null
  responseBody?: string | null
  durationMs: number | null
  attempt: number
  errorMessage: string | null
  triggeredAt: string
  completedAt: string | null
  nextRetryAt?: string | null
}

// ── Storage Config ──────────────────────────────────────────────
export interface StorageProviderField {
  key: string
  label: string
  type: 'text' | 'password'
  required: boolean
  placeholder?: string
}

export interface StorageProvider {
  value: string
  name: string
  fields: StorageProviderField[]
  supportsRegion: boolean
  supportsEndpoint: boolean
  defaultForcePathStyle: boolean
}

export interface StorageConfig {
  id: string
  provider: string
  bucket: string
  region: string | null
  endpoint: string | null
  prefix: string | null
  forcePathStyle: boolean
  isActive: boolean
  lastTestedAt: string | null
  createdAt: string | null
  updatedAt: string | null
}

export interface PdfLabelOverride {
  visible?: boolean
  text?: string | null
}

export interface PdfTemplateInfo {
  slug: string
  name: string
  description: string
  defaultColor: string
}

export interface PdfTemplateConfig {
  id: string
  templateSlug: string
  primaryColor: string | null
  fontFamily: string | null
  showLogo: boolean
  showBankInfo: boolean
  showVatInRon: boolean
  bankDisplaySection: 'supplier' | 'payment' | 'both'
  bankDisplayMode: 'stacked' | 'inline'
  defaultNotes: string | null
  defaultPaymentTerms: string | null
  defaultPaymentMethod: string | null
  footerText: string | null
  customCss: string | null
  labelOverrides: Record<string, PdfLabelOverride> | null
}

// ── Balance Analysis ───────────────────────────────────────────────
export interface TrialBalance {
  id: string
  year: number
  month: number
  originalFilename: string
  status: 'pending' | 'processing' | 'completed' | 'failed'
  totalAccounts: number
  error: string | null
  processedAt: string | null
  createdAt: string
}

export interface BalanceIndicators {
  revenue: string
  expenses: string
  netProfit: string
  turnover: string
  salaries: string
  profitTax: string
  supplierDebts: string
  clientReceivables: string
  bankBalance: string
  cashBalance: string
}

export interface BalanceMonthlyEvolution {
  month: number
  revenue: string
  expenses: string
  profit: string
}

export interface BalanceProfitability {
  profitMargin: number
  expenseRatio: number
  salaryRatio: number
}

export interface BalanceTopExpense {
  accountCode: string
  accountName: string
  amount: string
  percentage: number
}

export interface BalanceYoyComparison {
  currentYear: number
  previousYear: number
  current: { revenue: string; expenses: string; profit: string }
  previous: { revenue: string; expenses: string; profit: string }
  changes: { revenue: number; expenses: number; profit: number }
}

export type RatioStatus = 'normal' | 'warning' | 'critical' | 'na'

export interface RatioValue {
  value: number | null
  status: RatioStatus
}

export interface AmountValue {
  value: string | null
  status: RatioStatus
}

export interface BalanceSheet {
  hasData: boolean
  currentAssets: string
  fixedAssets: string
  totalAssets: string
  inventory: string
  receivables: string
  cash: string
  bank: string
  securities: string
  currentLiabilities: string
  longTermDebt: string
  totalLiabilities: string
  supplierDebts: string
  salaryDebts: string
  taxDebts: string
  vatPayable: string
  shortTermDebt: string
  equity: string
  depreciation: string
  interestExpense: string
  cogs: string
  servicesExpense: string
}

export interface BalanceLiquidity {
  hasData: boolean
  currentRatio?: RatioValue
  quickRatio?: RatioValue
  cashRatio?: RatioValue
  workingCapital?: AmountValue
  workingCapitalLongTerm?: AmountValue
  workingCapitalRequirement?: AmountValue
  netCash?: AmountValue
}

export interface BalanceSolvency {
  hasData: boolean
  debtToEquity?: RatioValue
  financialAutonomy?: RatioValue
  debtRatio?: RatioValue
  generalSolvency?: RatioValue
  interestCoverage?: RatioValue
}

export interface BalanceProfitabilityRatios {
  hasData: boolean
  grossMargin?: RatioValue
  operatingMargin?: RatioValue
  ebitdaMargin?: RatioValue
  netMargin?: RatioValue
  returnOnAssets?: RatioValue
  returnOnEquity?: RatioValue
  returnOnCapitalEmployed?: RatioValue
  ebit?: string
  ebitda?: string
}

export interface BalanceEfficiency {
  hasData: boolean
  assetTurnover?: RatioValue
  fixedAssetTurnover?: RatioValue
  inventoryTurnover?: RatioValue
  inventoryDays?: RatioValue
  dso?: RatioValue
  dpo?: RatioValue
  cashConversionCycle?: RatioValue
}

export interface BalanceFiscal {
  hasData: boolean
  vatPayable?: AmountValue
  salaryDebts?: AmountValue
  stateTaxDebts?: AmountValue
  microThreshold?: {
    isMicro: boolean
    plafonEur: number
    plafonRon: string
    revenueEur: string
    usagePercent: number
    status: RatioStatus
  }
  vatThreshold?: {
    isVatPayer: boolean
    plafonRon: string
    usagePercent: number
    status: RatioStatus
  }
}

export interface BalanceCashflow {
  hasData: boolean
  cashRunwayMonths?: RatioValue
  monthlyBurnRate?: AmountValue
  breakEvenRevenue?: AmountValue
  breakEvenMonths?: RatioValue
  contributionRatePercent?: number
  operatingLeverage?: RatioValue
}

export interface BalanceAgingBucket {
  range: '0-30' | '31-60' | '61-90' | '90+'
  amount: string
}

export interface BalanceAging {
  buckets: BalanceAgingBucket[]
  totalUnpaid: string
  totalCount: number
  countOver90: number
  percentOver90: number
  overdueStatus: RatioStatus
  estimatedProvision: string
}

export interface BalanceClientConcentration {
  top5SharePercent: number
  top10SharePercent: number
  top5Status: RatioStatus
  topClients: Array<{ name: string; revenue: string; percent: number }>
  totalRevenue: string
}

export interface BalanceAnalysisReport {
  year: number
  balances: TrialBalance[]
  indicators: BalanceIndicators
  monthlyEvolution: BalanceMonthlyEvolution[]
  profitability: BalanceProfitability
  topExpenses: BalanceTopExpense[]
  yoyComparison: BalanceYoyComparison
  balanceSheet: BalanceSheet
  liquidity: BalanceLiquidity
  solvency: BalanceSolvency
  profitabilityRatios: BalanceProfitabilityRatios
  efficiency: BalanceEfficiency
  fiscal: BalanceFiscal
  cashflow: BalanceCashflow
  aging: BalanceAging
  concentration: BalanceClientConcentration
  profitTaxEstimate: BalanceProfitTaxEstimate
}

export interface BalanceProfitTaxEstimateRow {
  revenue: string
  invoicedExpenses: string
  grossProfit: string
  estimatedProfitTax: string
  microTax1: string
  microTax3: string
  invoiceCount: { outgoing: number, incoming: number }
  invoicedExpenseShare: number | null
}

export interface BalanceProfitTaxEstimateQuarter extends BalanceProfitTaxEstimateRow {
  quarter: number
  from: string
  to: string
  closed: boolean
}

export interface BalanceProfitTaxEstimate {
  hasData: boolean
  year: number
  currency: 'RON'
  profitTaxRate: number
  fxSource: string
  missingRates: string[]
  quarters: BalanceProfitTaxEstimateQuarter[]
  ytd: BalanceProfitTaxEstimateRow
  tips: BalanceProfitTaxTip[]
}

export interface BalanceProfitTaxTip {
  code: 'sponsorship' | 'reinvested_profit' | 'missing_expenses' | 'dividends' | 'employee_benefits' | 'rd_deduction' | 'advance_payments' | string
  level: 'action' | 'warning' | 'info'
  params: Record<string, string | number>
}

// ── Tax Declarations ──────────────────────────────────────────────
export interface TaxDeclaration {
  id: string
  companyId: string
  type: DeclarationType
  status: DeclarationStatus
  year: number
  month: number
  periodType: string
  data: Record<string, unknown> | null
  metadata: Record<string, unknown> | null
  anafUploadId: string | null
  errorMessage: string | null
  submittedAt: string | null
  acceptedAt: string | null
  createdAt: string | null
  updatedAt: string | null
  dosarId?: string | null
}

export interface CreateDeclarationPayload {
  type: string
  year: number
  month: number
  periodType?: string
}

// ── Fleet (parc auto) and expiry items ──────────────────────────────
export type VehicleOwnership = 'own' | 'leasing' | 'rented'
export type ExpiryKind = 'rca' | 'itp' | 'rovinieta' | 'casco' | 'tahograf' | 'extinctor' | 'trusa_medicala' | 'licenta_transport' | 'copie_conforma' | 'leasing' | 'certificat_digital' | 'contract' | 'autorizatie' | 'other'
export type ExpiryStatus = 'ok' | 'due' | 'expired' | 'renewed'

export interface Vehicle {
  id: string
  companyId: string
  plate: string
  vin: string | null
  make: string | null
  model: string | null
  year: number | null
  fuel: string | null
  ownership: VehicleOwnership
  driverName: string | null
  notes?: string | null
  active: boolean
  displayName: string
  createdAt: string
  updatedAt: string
}

/** Flat row of an expiry item as returned by /expiries/upcoming and inside the vehicle list */
export interface ExpiryRow {
  id: string
  kind: ExpiryKind
  label: string
  number: string | null
  provider: string | null
  validFrom: string | null
  expiresAt: string
  daysLeft: number
  status: ExpiryStatus
  remindDaysBefore: number
  vehicleId: string | null
  vehicle: { id: string, plate: string, displayName: string } | null
  notes: string | null
}

export interface ExpiryItem extends Omit<ExpiryRow, 'notes'> {
  companyId: string
  notes?: string | null
  renewedFromId: string | null
  closedAt: string | null
  createdAt: string
  updatedAt: string
}

export interface VehicleExpirySummary {
  nextExpiry: ExpiryRow | null
  counts: { expired: number, due: number, ok: number }
}

export interface VehicleListResponse {
  data: Vehicle[]
  expiries: Record<string, VehicleExpirySummary>
  total: number
  ownerships: VehicleOwnership[]
  fuels: string[]
}

export interface VehicleDetail {
  vehicle: Vehicle
  expiries: ExpiryItem[]
  counts: { total: number, expired: number, due: number, ok: number }
  nextExpiry: ExpiryRow | null
}

export interface ExpiryKindInfo { kind: ExpiryKind, label: string, vehicle: boolean, months: number | null }

// ── Remote signing (sign on the computer that runs the agent, from another device) ──

export interface RemoteSigningCertificate {
  id: string
  subject: string
  issuer: string
  notAfter: string | null
  kind?: 'token' | 'cloud' | 'software'
}

export interface RemoteSigningAgent {
  id: string
  name: string
  platform: 'darwin' | 'win32' | 'linux' | string
  version: string | null
  publicKey: string
  online: boolean
  locked: boolean
  tokenPresent: boolean
  certificates: RemoteSigningCertificate[]
  lastSeenAt: string | null
  createdAt: string
}

export interface RemoteSigningAgentsResponse {
  available: boolean
  ttlSeconds: number
  maxDocuments: number
  maxFileBytes: number
  /** All files of one request together. */
  maxTotalBytes: number
  data: RemoteSigningAgent[]
}

export type RemoteSignState = 'pending' | 'claimed' | 'signed' | 'failed' | 'expired' | 'cancelled'

export type RemoteSignFailure =
  | 'wrong-pin' | 'locked' | 'expired' | 'envelope' | 'mismatch' | 'certificate-missing'
  | 'certificate-unsupported' | 'download' | 'too-large' | 'signing' | 'upload' | 'agent-silent'

export interface RemoteSignDocument {
  id: string
  name: string
  sha256: string
  size: number
  outcome: 'signed' | 'failed' | 'skipped' | null
  message: string | null
  signed: boolean
  signedName: string | null
  signedSha256: string | null
  signedSize: number | null
}

export interface RemoteSignRequest {
  id: string
  agentId: string
  state: RemoteSignState
  failure: RemoteSignFailure | string | null
  message: string | null
  certificateId: string
  createdAt: string
  expiresAt: string
  claimedAt: string | null
  finishedAt: string | null
  documents: RemoteSignDocument[]
}

/** What the local agent (≥ 1.11.0) reports at GET /remote. */
export interface LocalRemoteStatus {
  enabled: boolean
  agentId: string | null
  apiBase: string | null
  companyId: string | null
  organizationId: string | null
  publicKey: string | null
  wrongPins: number
  lockedAt: string | null
  lastSeenAt: string | null
  lastError: string | null
  lastSignedAt: string | null
  name: string
  platform: string
  locked: boolean
}
