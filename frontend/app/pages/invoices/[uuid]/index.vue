<template>
  <UDashboardPanel>
    <template #header>
      <UDashboardNavbar>
        <template #leading>
          <UDashboardSidebarCollapse />
        </template>
      </UDashboardNavbar>
    </template>

    <template #body>
      <div v-if="invoice" class="space-y-6">

        <!-- Header: breadcrumb, title with states, actions, figures -->
        <div class="flex flex-col gap-4">
          <div class="flex items-center justify-between gap-3">
            <div class="flex min-w-0 items-center gap-2 text-sm text-muted">
              <UButton icon="i-lucide-arrow-left" variant="outline" color="neutral" size="sm" to="/invoices" :aria-label="$t('common.back')" class="shrink-0" />
              <NuxtLink to="/invoices" class="hover:text-highlighted">{{ $t('invoices.title') }}</NuxtLink>
              <span class="text-dimmed">/</span>
              <span class="truncate font-semibold text-highlighted">{{ invoice.number }}</span>
            </div>
            <!-- Prev / Next navigation -->
            <div v-if="adjacentInvoices.prev || adjacentInvoices.next" class="flex shrink-0 items-center gap-0.5">
              <UTooltip :text="adjacentInvoices.prev ? adjacentInvoices.prev.number : $t('invoices.noPrevious')">
                <UButton
                  icon="i-lucide-chevron-left"
                  variant="ghost"
                  color="neutral"
                  size="sm"
                  :disabled="!adjacentInvoices.prev"
                  :to="adjacentInvoices.prev ? `/invoices/${adjacentInvoices.prev.id}` : undefined"
                />
              </UTooltip>
              <UTooltip :text="adjacentInvoices.next ? adjacentInvoices.next.number : $t('invoices.noNext')">
                <UButton
                  icon="i-lucide-chevron-right"
                  variant="ghost"
                  color="neutral"
                  size="sm"
                  :disabled="!adjacentInvoices.next"
                  :to="adjacentInvoices.next ? `/invoices/${adjacentInvoices.next.id}` : undefined"
                />
              </UTooltip>
            </div>
          </div>

          <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="min-w-0 space-y-2">
              <div class="flex flex-wrap items-center gap-2">
                <h1 class="mr-1 truncate text-2xl font-bold tracking-tight text-highlighted">
                  <span v-if="invoice.invoiceTypeCode" class="text-sm font-bold text-primary tabular-nums mr-1.5">{{ invoiceTypeCodeShort[invoice.invoiceTypeCode] || '' }}</span>{{ invoice.number }}
                </h1>
                <UBadge :color="directionColor(invoice.direction)" variant="subtle">
                  {{ invoice.direction === 'incoming' ? $t('common.incoming') : $t('common.outgoing') }}
                </UBadge>
                <UBadge :color="statusColor(invoice.status)" variant="subtle">
                  {{ $t(`documentStatus.${invoice.status}`) }}
                </UBadge>
                <UBadge v-if="invoice.paidAt" color="success" variant="subtle">
                  {{ $t('documentStatus.paid') }}
                </UBadge>
                <UBadge v-else-if="!invoice.paidAt && Number(invoice.amountPaid) > 0" color="warning" variant="subtle">
                  {{ $t('documentStatus.partially_paid') }}
                </UBadge>
                <UBadge v-if="isOverdue" color="error" variant="subtle">
                  {{ $t('documentStatus.overdue') }}
                </UBadge>
                <UBadge v-if="invoice.isDuplicate" color="warning" variant="subtle">
                  {{ $t('invoices.isDuplicate') }}
                </UBadge>
                <UBadge v-if="invoice.isLateSubmission" color="error" variant="subtle">
                  {{ $t('invoices.isLateSubmission') }}
                </UBadge>
                <UBadge v-if="invoice.cancelledAt && invoice.status !== 'cancelled'" color="error" variant="subtle">
                  {{ $t('documentStatus.cancelled') }}
                </UBadge>
              </div>
              <p class="text-sm text-muted">
                <template v-if="invoice.direction === 'incoming'">
                  {{ $t('invoices.detail.from') }}
                  <NuxtLink v-if="invoice.supplier" :to="`/suppliers/${invoice.supplier.id}`" class="font-semibold text-(--ui-primary) hover:underline">{{ invoice.senderName }}</NuxtLink>
                  <span v-else class="font-semibold text-highlighted">{{ invoice.senderName || '-' }}</span>
                </template>
                <template v-else>
                  {{ $t('invoices.detail.to') }}
                  <NuxtLink v-if="invoice.client" :to="`/clients/${invoice.client.id}`" class="font-semibold text-(--ui-primary) hover:underline">{{ invoice.receiverName }}</NuxtLink>
                  <span v-else class="font-semibold text-highlighted">{{ invoice.receiverName || '-' }}</span>
                </template>
                · {{ $t('invoices.detail.issuedOn', { date: formatDate(invoice.issueDate) }) }}
              </p>
            </div>

            <!-- Actions -->
            <div class="flex flex-wrap items-center gap-2">
              <!-- Primary CTA -->
              <UButton v-if="invoice.status === 'draft'" icon="i-lucide-file-check" color="primary" :loading="issuing" @click="issueModalOpen = true">
                {{ $t('invoices.issue') }}
              </UButton>
              <UButton
                v-else-if="isRoClient && invoice.status !== 'cancelled' && invoice.status !== 'sent_to_provider' && (!invoice.anafUploadId || invoice.status === 'rejected')"
                icon="i-lucide-send"
                color="primary"
                :loading="submitting"
                @click="submitModalOpen = true"
              >
                {{ $t('invoices.submitToAnaf') }}
              </UButton>

              <!-- Payment: the main action once the invoice is with ANAF, a quieter one before that -->
              <UButton
                v-if="canRecordPayment"
                icon="i-lucide-banknote"
                color="primary"
                :variant="invoice.status === 'draft' || (isRoClient && invoice.status !== 'sent_to_provider' && (!invoice.anafUploadId || invoice.status === 'rejected')) ? 'soft' : 'solid'"
                @click="paymentModalOpen = true"
              >
                {{ $t('invoices.recordPayment') }}
              </UButton>
              <UButton
                v-else-if="invoice.status !== 'draft' && invoice.status !== 'cancelled' && invoice.paidAt && Number(invoice.total) >= 0"
                icon="i-lucide-circle-check"
                color="success"
                variant="soft"
                :loading="updatingPayment"
                @click="markUnpaidModalOpen = true"
              >
                {{ $t('invoices.markUnpaid') }}
              </UButton>

              <!-- Documents dropdown -->
              <UDropdownMenu :items="downloadMenuItems">
                <UButton icon="i-lucide-file-down" variant="outline" color="neutral" :loading="viewingPdf || downloadingPdf">
                  {{ $t('invoices.documents') }}
                  <UIcon name="i-lucide-chevron-down" class="size-3.5" />
                </UButton>
              </UDropdownMenu>

              <div class="hidden h-6 w-px bg-(--ui-border) sm:block" />

              <!-- Share Link -->
              <UTooltip v-if="canContactClient" :text="$t('invoices.copyShareLink')">
                <UButton
                  :icon="paymentLinkCopied ? 'i-lucide-check' : 'i-lucide-link'"
                  :color="paymentLinkCopied ? 'success' : 'neutral'"
                  variant="outline"
                  :loading="creatingPaymentLink"
                  :aria-label="$t('invoices.copyShareLink')"
                  @click="copyPaymentLink"
                />
              </UTooltip>

              <!-- Email (outgoing, not draft/cancelled) -->
              <UTooltip v-if="canContactClient" :text="$t('invoices.sendEmail')">
                <UButton icon="i-lucide-mail" variant="outline" color="neutral" :aria-label="$t('invoices.sendEmail')" @click="emailModalOpen = true" />
              </UTooltip>

              <!-- Message to the issuer through SPV (received e-Factura with an upload index) -->
              <UTooltip v-if="invoice.direction === 'incoming' && invoice.anafUploadId" :text="$t('invoices.issuerMessage.button')">
                <UButton icon="i-lucide-message-square-reply" variant="outline" color="neutral" :aria-label="$t('invoices.issuerMessage.button')" @click="openIssuerMessage" />
              </UTooltip>

              <!-- Verify signature -->
              <UTooltip v-if="invoice.anafMessageId" :text="signatureLabel">
                <UButton
                  :icon="signatureIcon"
                  :color="signatureColor"
                  :variant="signatureResult ? 'subtle' : 'outline'"
                  :loading="verifyingSignature"
                  :aria-label="signatureLabel"
                  @click="verifySignature"
                />
              </UTooltip>

              <!-- More actions dropdown -->
              <UDropdownMenu :items="moreActionsItems">
                <UButton icon="i-lucide-ellipsis" variant="outline" color="neutral" :aria-label="$t('common.actions')" />
              </UDropdownMenu>
            </div>
          </div>

          <SharedStatStrip :items="summaryItems" />
        </div>

        <!-- Non-editable banner -->
        <div
          v-if="invoice.anafUploadId && invoice.status !== 'rejected' && invoice.direction === 'outgoing' && !invoice.cancelledAt && !invoice.parentDocumentId && !invoice.refundInvoices?.length"
          class="px-4 py-3 rounded-lg border border-amber-200 dark:border-amber-800 bg-amber-50 dark:bg-amber-950/30"
        >
          <div class="flex items-start justify-between gap-3">
            <div class="flex items-start gap-3 text-sm">
              <UIcon name="i-lucide-info" class="text-amber-500 mt-0.5 shrink-0 size-5" />
              <span class="text-amber-800 dark:text-amber-200">{{ $t('invoices.notEditableBanner') }}</span>
            </div>
            <UButton
              icon="i-lucide-file-minus"
              color="warning"
              variant="subtle"
              size="sm"
              @click="openRefundSlideover"
            >
              {{ $t('invoices.createRefund') }}
            </UButton>
          </div>
        </div>

        <!-- Refund relationship banner -->
        <div
          v-if="invoice.parentDocumentId"
          class="px-4 py-3 rounded-lg border border-amber-200 dark:border-amber-800 bg-amber-50 dark:bg-amber-950/30"
        >
          <div class="flex items-center justify-between gap-3">
            <div class="flex items-center gap-2 text-sm">
              <UIcon name="i-lucide-file-minus" class="text-amber-500 shrink-0 size-5" />
              <span class="text-amber-800 dark:text-amber-200">{{ $t('invoices.refundOfBanner', { number: invoice.parentDocumentNumber }) }}</span>
            </div>
            <UButton
              icon="i-lucide-external-link"
              variant="subtle"
              color="warning"
              size="sm"
              :to="`/invoices/${invoice.parentDocumentId}`"
            >
              {{ $t('invoices.refundOfLink') }}
            </UButton>
          </div>
        </div>

        <!-- Refunded banner -->
        <div
          v-if="invoice.refundInvoices?.length"
          class="px-4 py-3 rounded-lg border border-amber-200 dark:border-amber-800 bg-amber-50 dark:bg-amber-950/30"
        >
          <div class="flex items-center justify-between gap-3">
            <div class="flex items-center gap-2 text-sm">
              <UIcon name="i-lucide-file-x" class="text-amber-500 shrink-0 size-5" />
              <span class="text-amber-800 dark:text-amber-200">{{ $t('invoices.refundedBanner') }}</span>
            </div>
            <div class="flex flex-wrap gap-2">
              <UButton
                v-for="refundInv in invoice.refundInvoices"
                :key="refundInv.id"
                icon="i-lucide-external-link"
                variant="subtle"
                color="warning"
                size="sm"
                :to="`/invoices/${refundInv.id}`"
              >
                {{ $t('invoices.refundedLink') }} {{ refundInv.number }}
              </UButton>
            </div>
          </div>
        </div>

        <!-- Scheduled ANAF send info -->
        <div
          v-if="isRoClient && invoice.scheduledSendAt && !invoice.anafUploadId"
          class="px-4 py-3 rounded-lg border border-blue-200 dark:border-blue-800 bg-blue-50 dark:bg-blue-950/30"
        >
          <div class="flex items-center gap-2 text-sm">
            <UIcon name="i-lucide-clock" class="text-blue-500 shrink-0 size-5" />
            <span class="text-blue-800 dark:text-blue-200">{{ $t('invoices.scheduledSendAt', { date: formatDateTime(invoice.scheduledSendAt) }) }} <span class="text-blue-600/70 dark:text-blue-300/70">({{ formatRelative(invoice.scheduledSendAt) }})</span></span>
          </div>
        </div>

        <!-- Validation loading -->
        <div v-if="validating && !validationResult" class="flex items-center gap-2 text-sm text-(--ui-text-muted) p-3">
          <UIcon name="i-lucide-loader-2" class="animate-spin size-4" />
          {{ $t('invoices.validating') }}
        </div>

        <!-- Validation Results — success (clean inline) -->
        <div v-if="validationResult && validationResult.valid && !validationResult.errors.length && !validationResult.warnings.length" class="flex items-center gap-2 text-sm text-green-600 dark:text-green-400 px-3 py-2">
          <UIcon name="i-lucide-circle-check" class="size-4 shrink-0" />
          <span class="font-medium">{{ $t('invoices.validationPassed') }}</span>
          <UBadge v-if="!validationResult.schematronAvailable" color="warning" variant="subtle" size="sm">
            {{ $t('invoices.schematronUnavailable') }}
          </UBadge>
        </div>

        <!-- Validation Results — errors/warnings -->
        <div v-else-if="validationResult" class="p-4 rounded-lg border border-red-200 dark:border-red-800">
          <div class="flex items-center gap-2 mb-3">
            <UIcon name="i-lucide-circle-x" class="text-red-500 size-5" />
            <h3 class="font-semibold text-red-600">{{ $t('invoices.validationFailed') }}</h3>
            <UBadge v-if="!validationResult.schematronAvailable" color="warning" variant="subtle" size="sm">
              {{ $t('invoices.schematronUnavailable') }}
            </UBadge>
          </div>
          <div v-if="validationResult.errors.length" class="space-y-2">
            <div v-for="(err, i) in validationResult.errors" :key="i" class="flex items-start gap-2 text-sm">
              <UIcon name="i-lucide-x" class="text-red-500 mt-0.5 shrink-0" />
              <div>
                <span class="font-medium">{{ localizeValidationMessage(err.message) }}</span>
                <span v-if="err.ruleId" class="text-(--ui-text-muted) ml-1">[{{ err.ruleId }}]</span>
                <UBadge variant="subtle" size="xs" class="ml-1">{{ err.source }}</UBadge>
                <span v-if="err.location" class="text-(--ui-text-muted) ml-1 text-xs">{{ err.location }}</span>
              </div>
            </div>
          </div>
          <div v-if="validationResult.warnings.length" class="mt-3 space-y-1">
            <div v-for="(warn, i) in validationResult.warnings" :key="i" class="flex items-start gap-2 text-sm text-amber-600">
              <UIcon name="i-lucide-alert-triangle" class="mt-0.5 shrink-0" />
              <span>{{ localizeValidationMessage(warn) }}</span>
            </div>
          </div>
        </div>

        <UTabs v-model="activeTab" :items="tabs" variant="link" :ui="{ list: 'overflow-x-auto' }">
          <template #details>
            <div class="mt-4 grid grid-cols-1 items-start gap-6 xl:grid-cols-[minmax(0,1fr)_20rem]">
              <div class="min-w-0 space-y-4">

                <!-- Seller / Buyer -->
                <section class="grid grid-cols-1 overflow-hidden rounded-lg border border-default bg-default md:grid-cols-2 md:divide-x md:divide-(--ui-border) max-md:divide-y max-md:divide-(--ui-border)">
                  <div class="p-4">
                    <div class="mb-1.5 flex items-center justify-between gap-2">
                      <h3 class="text-xs font-semibold uppercase tracking-wide text-muted">{{ $t('invoices.seller') }}</h3>
                      <UButton v-if="invoice.supplier" variant="link" size="xs" class="p-0" :to="`/suppliers/${invoice.supplier.id}`">
                        {{ $t('common.view') }}
                      </UButton>
                    </div>
                    <div class="mb-1.5 text-base font-bold text-highlighted">{{ invoice.senderName || '-' }}</div>
                    <dl class="text-sm">
                      <div v-for="row in sellerRows" :key="row.label" class="flex justify-between gap-4 py-1">
                        <dt class="shrink-0 text-muted">{{ row.label }}</dt>
                        <dd class="min-w-0 break-words text-right font-medium text-highlighted" :class="row.mono ? 'font-mono text-xs' : ''">{{ row.value }}</dd>
                      </div>
                    </dl>
                  </div>
                  <div class="p-4">
                    <div class="mb-1.5 flex items-center justify-between gap-2">
                      <h3 class="text-xs font-semibold uppercase tracking-wide text-muted">{{ $t('invoices.buyer') }}</h3>
                      <UButton v-if="invoice.client" variant="link" size="xs" class="p-0" :to="`/clients/${invoice.client.id}`">
                        {{ $t('common.view') }}
                      </UButton>
                    </div>
                    <div class="mb-1.5 text-base font-bold text-highlighted">{{ invoice.receiverName || '-' }}</div>
                    <dl class="text-sm">
                      <div v-for="row in buyerRows" :key="row.label" class="flex justify-between gap-4 py-1">
                        <dt class="shrink-0 text-muted">{{ row.label }}</dt>
                        <dd class="min-w-0 break-words text-right font-medium text-highlighted" :class="row.mono ? 'font-mono text-xs' : ''">{{ row.value }}</dd>
                      </div>
                    </dl>
                  </div>
                </section>

                <!-- Cancellation info -->
                <section v-if="invoice.cancelledAt" class="rounded-lg border border-error/25 bg-default p-4">
                  <h3 class="mb-2 flex items-center gap-1.5 text-sm font-semibold text-error"><UIcon name="i-lucide-ban" class="size-3.5" />{{ $t('invoices.cancelledAt') }}</h3>
                  <dl class="text-sm">
                    <div class="flex justify-between gap-4 py-1">
                      <dt class="text-muted">{{ $t('common.date') }}</dt>
                      <dd class="font-medium text-highlighted">{{ formatDate(invoice.cancelledAt) }}</dd>
                    </div>
                    <div v-if="invoice.cancellationReason" class="flex justify-between gap-4 py-1">
                      <dt class="shrink-0 text-muted">{{ $t('invoices.cancellationReason') }}</dt>
                      <dd class="min-w-0 break-words text-right font-medium text-highlighted">{{ invoice.cancellationReason }}</dd>
                    </div>
                  </dl>
                </section>

                <!-- Invoice lines -->
                <section class="overflow-hidden rounded-lg border border-default bg-default">
                  <header class="flex items-center justify-between gap-3 border-b border-default px-4 py-3">
                    <h3 class="text-sm font-semibold text-highlighted">{{ $t('invoices.lines') }}</h3>
                    <span class="text-xs text-muted">{{ $t('invoices.detail.linesCount', { count: invoice.lines?.length || 0, currency: invoice.currency }) }}</span>
                  </header>
                  <UTable :data="invoice.lines || []" :columns="lineColumns">
                    <template #unitOfMeasure-cell="{ row }">
                      {{ unitLabel(String(row.original.unitOfMeasure ?? '')) }}
                    </template>
                    <template #description-cell="{ row }">
                      <NuxtLink v-if="row.original.productId" :to="`/products/${row.original.productId}`" class="font-medium text-(--ui-primary) hover:underline">
                        {{ row.original.description }}
                      </NuxtLink>
                      <span v-else class="font-medium text-highlighted">{{ row.original.description }}</span>
                    </template>
                  </UTable>
                  <div class="flex justify-end border-t border-default px-4 py-3">
                    <dl class="min-w-56 space-y-1 text-sm">
                      <div class="flex justify-between gap-8">
                        <dt class="text-muted">{{ $t('invoices.subtotal') }}</dt>
                        <dd class="tabular-nums font-semibold text-highlighted">{{ formatMoney(invoice.subtotal, invoice.currency) }}</dd>
                      </div>
                      <div class="flex justify-between gap-8">
                        <dt class="text-muted">TVA</dt>
                        <dd class="tabular-nums font-semibold text-highlighted">{{ formatMoney(invoice.vatTotal, invoice.currency) }}</dd>
                      </div>
                      <div class="mt-2 flex justify-between gap-8 border-t border-default pt-2 text-base font-bold text-highlighted">
                        <dt>{{ $t('invoices.total') }}</dt>
                        <dd class="tabular-nums">{{ formatMoney(invoice.total, invoice.currency) }}</dd>
                      </div>
                    </dl>
                  </div>
                </section>

                <!-- Notes -->
                <section v-if="invoice.notes" class="rounded-lg border border-default bg-default">
                  <header class="border-b border-default px-4 py-3">
                    <h3 class="text-sm font-semibold text-highlighted">{{ $t('common.notes') }}</h3>
                  </header>
                  <p class="whitespace-pre-line px-4 py-3 text-sm text-toned">{{ invoice.notes }}</p>
                </section>

                <div v-if="invoice?.id" class="empty:hidden">
                  <InsightsInvoiceInsights :key="invoice.id" :invoice-id="invoice.id" />
                </div>
              </div>

              <aside class="min-w-0 space-y-4">
                <InvoicesDetailEfacturaCard
                  v-if="showEfactura"
                  :invoice="invoice"
                  :events="events"
                  :signature-result="signatureResult"
                  :verifying="verifyingSignature"
                  @verify="verifySignature"
                />

                <section class="rounded-lg border border-default bg-default">
                  <header class="border-b border-default px-4 py-3">
                    <h3 class="text-sm font-semibold text-highlighted">{{ $t('invoices.detail.documentDetails') }}</h3>
                  </header>
                  <dl class="px-4 py-2 text-sm">
                    <div v-for="row in documentRows" :key="row.label" class="flex justify-between gap-4 py-1.5">
                      <dt class="shrink-0 text-muted">{{ row.label }}</dt>
                      <dd class="min-w-0 break-words text-right font-semibold" :class="row.tone || 'text-highlighted'">{{ row.value }}</dd>
                    </div>
                  </dl>
                </section>

                <SharedRelatedCard v-if="invoice" type="invoice" :id="invoice.id" />
              </aside>
            </div>
          </template>

          <template #xml>
            <InvoicesDetailXmlPanel
              :xml="xmlContent"
              :highlighted="highlightedXml"
              :loading="loadingXml"
              :copied="copied"
              :validating="validating"
              :validation-result="validationResult"
              :has-signature="!!invoice.anafMessageId"
              :can-download-signature="invoice.status === 'validated'"
              :signature-result="signatureResult"
              :verifying="verifyingSignature"
              @copy="copyXml"
              @download="downloadXml"
              @download-signature="downloadSignature"
              @verify="verifySignature"
            />
          </template>

          <template #events>
            <UCard class="mt-4">
              <div v-if="events.length" class="space-y-0">
                <div v-for="(event, idx) in events" :key="event.id" class="flex gap-3">
                  <!-- Timeline line + dot -->
                  <div class="flex flex-col items-center">
                    <div class="size-3 rounded-full shrink-0 mt-1.5" :class="{
                      'bg-green-500': event.newStatus === 'validated',
                      'bg-red-500': event.newStatus === 'rejected' || event.newStatus === 'cancelled',
                      'bg-amber-500': event.newStatus === 'sent_to_provider',
                      'bg-blue-500': event.newStatus === 'issued' || event.newStatus === 'synced',
                      'bg-(--ui-text-muted)': !['validated','rejected','cancelled','sent_to_provider','issued','synced'].includes(event.newStatus),
                    }" />
                    <div v-if="idx < events.length - 1" class="w-px flex-1 bg-(--ui-border) my-1" />
                  </div>
                  <!-- Content -->
                  <div class="pb-5 min-w-0 flex-1">
                    <p class="text-sm font-medium">{{ getEventTitle(event) }}</p>
                    <p class="text-xs text-(--ui-text-muted) mt-0.5">
                      {{ formatDateTime(event.createdAt) }}
                      <span v-if="event.createdBy"> · {{ event.createdBy }}</span>
                    </p>
                    <!-- Rejection error callout -->
                    <div
                      v-if="event.metadata?.action === 'anaf_rejected' && event.metadata?.error"
                      class="mt-2 rounded-lg bg-red-50 dark:bg-red-950/30 border border-red-200 dark:border-red-800 px-3 py-2"
                    >
                      <div class="flex items-start gap-2">
                        <UIcon name="i-lucide-alert-circle" class="size-4 shrink-0 text-red-500 mt-0.5" />
                        <p class="text-xs text-red-700 dark:text-red-300 break-words">{{ event.metadata.error }}</p>
                      </div>
                      <button
                        v-if="invoice?.anafDownloadId"
                        class="mt-2 inline-flex items-center gap-1.5 text-xs font-medium text-red-600 dark:text-red-400 hover:underline cursor-pointer"
                        @click="downloadAnafResponse"
                      >
                        <UIcon name="i-lucide-download" class="size-3.5" />
                        {{ $t('invoices.downloadAnafError') }}
                      </button>
                    </div>
                    <!-- Cancellation reason callout -->
                    <div
                      v-else-if="event.metadata?.action === 'cancelled' && event.metadata?.reason"
                      class="mt-2 flex items-start gap-2 rounded-lg bg-amber-50 dark:bg-amber-950/30 border border-amber-200 dark:border-amber-800 px-3 py-2"
                    >
                      <UIcon name="i-lucide-message-circle" class="size-4 shrink-0 text-amber-500 mt-0.5" />
                      <p class="text-xs text-amber-700 dark:text-amber-300">{{ event.metadata.reason }}</p>
                    </div>
                    <!-- Scheduled send info -->
                    <div
                      v-else-if="event.metadata?.action === 'submitted' && event.metadata?.scheduledSendAt"
                      class="mt-2 flex items-start gap-2 rounded-lg bg-blue-50 dark:bg-blue-950/30 border border-blue-200 dark:border-blue-800 px-3 py-2"
                    >
                      <UIcon name="i-lucide-clock" class="size-4 shrink-0 text-blue-500 mt-0.5" />
                      <p class="text-xs text-blue-700 dark:text-blue-300">{{ $t('invoices.scheduledSendAt', { date: formatDateTime(event.metadata.scheduledSendAt) }) }}</p>
                    </div>
                    <!-- Auto submit scheduled -->
                    <div
                      v-else-if="event.metadata?.action === 'issued' && event.metadata?.scheduledSendAt"
                      class="mt-2 flex items-start gap-2 rounded-lg bg-blue-50 dark:bg-blue-950/30 border border-blue-200 dark:border-blue-800 px-3 py-2"
                    >
                      <UIcon name="i-lucide-timer" class="size-4 shrink-0 text-blue-500 mt-0.5" />
                      <p class="text-xs text-blue-700 dark:text-blue-300">{{ $t('invoices.scheduledSendAt', { date: formatDateTime(event.metadata.scheduledSendAt) }) }}</p>
                    </div>
                  </div>
                </div>
              </div>
              <UEmpty v-else icon="i-lucide-calendar" :title="$t('common.noData')" class="py-8" />
            </UCard>
          </template>

          <template #webhooks>
            <InvoicesDetailWebhooksPanel
              :deliveries="webhookDeliveries"
              :loading="loadingWebhooks"
              :retrying-id="retryingDeliveryId"
              @retry="retryWebhookDelivery"
            />
          </template>

          <template #payments>
            <div class="mt-4 grid grid-cols-1 items-start gap-6 xl:grid-cols-[minmax(0,1fr)_20rem]">
              <InvoicesPaymentHistory
                :payments="payments"
                :invoice="invoice"
                :can-delete="invoice.status !== 'cancelled'"
                @deleted="refreshInvoiceData"
                @receipt-issued="refreshInvoiceData"
              >
                <template #actions>
                  <UButton v-if="canRecordPayment" icon="i-lucide-plus" size="sm" variant="outline" color="neutral" @click="paymentModalOpen = true">
                    {{ $t('invoices.recordPayment') }}
                  </UButton>
                </template>
              </InvoicesPaymentHistory>

              <aside class="space-y-4">
                <section class="space-y-3 rounded-lg border border-default bg-default p-4">
                  <div>
                    <div class="text-xs text-muted">{{ $t('invoices.balance') }}</div>
                    <div class="text-3xl font-bold tabular-nums" :class="Number(invoice.balance) > 0 ? (isOverdue ? 'text-error' : 'text-warning') : 'text-success'">
                      {{ formatMoney(invoice.balance, invoice.currency) }}
                    </div>
                    <div v-if="invoice.paidAt" class="text-sm text-muted">{{ $t('invoices.detail.paidOn', { date: formatDate(invoice.paidAt) }) }}</div>
                    <div v-else-if="invoice.dueDate" class="text-sm text-muted">
                      {{ $t('invoices.dueDate') }}: {{ formatDate(invoice.dueDate) }}<span v-if="isOverdue">, {{ $t('invoices.detail.overdueBy', { days: daysOverdue }, daysOverdue) }}</span>
                    </div>
                  </div>
                  <template v-if="canRecordPayment">
                    <UButton icon="i-lucide-banknote" block @click="paymentModalOpen = true">{{ $t('invoices.recordPayment') }}</UButton>
                    <UButton v-if="Number(invoice.balance) > 0" icon="i-lucide-check" block variant="outline" color="neutral" @click="markPaidModalOpen = true">
                      {{ $t('invoices.markPaid') }}
                    </UButton>
                    <p v-if="Number(invoice.balance) > 0" class="text-xs text-muted">{{ $t('invoices.detail.payments.markPaidHint') }}</p>
                  </template>
                  <UButton
                    v-else-if="invoice.status !== 'draft' && invoice.status !== 'cancelled' && invoice.paidAt && Number(invoice.total) >= 0"
                    icon="i-lucide-undo-2"
                    block
                    variant="outline"
                    color="neutral"
                    :loading="updatingPayment"
                    @click="markUnpaidModalOpen = true"
                  >
                    {{ $t('invoices.markUnpaid') }}
                  </UButton>
                </section>

                <section v-if="canContactClient" class="space-y-2.5 rounded-lg border border-default bg-default p-4">
                  <h3 class="text-sm font-semibold text-highlighted">{{ $t('invoices.detail.payments.sendToClient') }}</h3>
                  <UButton
                    :icon="paymentLinkCopied ? 'i-lucide-check' : 'i-lucide-link'"
                    block
                    variant="outline"
                    :color="paymentLinkCopied ? 'success' : 'neutral'"
                    class="justify-start"
                    :loading="creatingPaymentLink"
                    @click="copyPaymentLink"
                  >
                    {{ $t('invoices.copyShareLink') }}
                  </UButton>
                  <UButton icon="i-lucide-mail" block variant="outline" color="neutral" class="justify-start" @click="emailModalOpen = true">
                    {{ $t('invoices.sendEmail') }}
                  </UButton>
                </section>
              </aside>
            </div>
          </template>

          <template #emails>
            <!-- Automatic overdue payment reminders -->
            <div v-if="showOverdueReminders" class="mt-4 rounded-lg border border-(--ui-border) p-3">
              <div class="flex items-center justify-between gap-3">
                <div class="flex items-center gap-2 text-sm min-w-0">
                  <UIcon name="i-lucide-bell-ring" class="shrink-0 size-5 text-(--ui-text-muted)" />
                  <div class="min-w-0">
                    <p v-if="invoice.overdueRemindersDisabled">{{ $t('invoices.overdueReminders.off') }}</p>
                    <p v-else-if="reminderRemindersEnabled">{{ $t('invoices.overdueReminders.on') }}</p>
                    <p v-if="invoice.lastOverdueReminderDays != null" class="text-xs text-(--ui-text-muted)">
                      {{ $t('invoices.overdueReminders.last', { days: invoice.lastOverdueReminderDays, date: formatDateTime(invoice.lastOverdueReminderAt) }) }}
                    </p>
                  </div>
                </div>
                <UButton
                  v-if="reminderRemindersEnabled"
                  :icon="invoice.overdueRemindersDisabled ? 'i-lucide-bell' : 'i-lucide-bell-off'"
                  color="neutral"
                  variant="subtle"
                  size="sm"
                  :loading="togglingReminders"
                  @click="toggleOverdueReminders"
                >
                  {{ invoice.overdueRemindersDisabled ? $t('invoices.overdueReminders.turnOn') : $t('invoices.overdueReminders.turnOff') }}
                </UButton>
              </div>
            </div>

            <!-- Scheduled email banner -->
            <div v-if="invoice.scheduledEmailAt" class="mt-4 rounded-lg border p-3" :class="isEmailBlocked ? 'border-amber-200 dark:border-amber-800 bg-amber-50 dark:bg-amber-950/30' : 'border-blue-200 dark:border-blue-800 bg-blue-50 dark:bg-blue-950/30'">
              <div class="flex items-center justify-between gap-3">
                <div class="flex items-center gap-2 text-sm">
                  <UIcon name="i-lucide-mail" :class="isEmailBlocked ? 'text-amber-500' : 'text-blue-500'" class="shrink-0 size-5" />
                  <span :class="isEmailBlocked ? 'text-amber-800 dark:text-amber-200' : 'text-blue-800 dark:text-blue-200'">
                    {{ isEmailBlocked
                      ? $t('invoices.scheduledEmailBlocked', { date: formatDateTime(invoice.scheduledEmailAt) })
                      : $t('invoices.scheduledEmailAt', { date: formatDateTime(invoice.scheduledEmailAt) })
                    }}
                  </span>
                </div>
                <UButton
                  icon="i-lucide-x"
                  :color="isEmailBlocked ? 'warning' : 'primary'"
                  variant="subtle"
                  size="sm"
                  @click="cancelScheduledEmail"
                >
                  {{ $t('invoices.cancelScheduledEmail') }}
                </UButton>
              </div>
            </div>

            <InvoicesDetailEmailsPanel :logs="emailLogs" :can-send="canContactClient" @send="emailModalOpen = true" />
          </template>

          <template #attachments>
            <UCard class="mt-4">
              <div class="space-y-3">
                <div v-for="att in invoice.attachments" :key="att.id" class="flex items-center justify-between p-3 rounded border border-(--ui-border)">
                  <div class="flex items-center gap-3">
                    <UIcon name="i-lucide-paperclip" class="text-(--ui-text-muted)" />
                    <div>
                      <div class="font-medium text-sm">{{ att.filename }}</div>
                      <div class="text-xs text-(--ui-text-muted)">{{ att.mimeType }} {{ att.size ? `(${formatSize(att.size)})` : '' }}</div>
                    </div>
                  </div>
                  <UButton icon="i-lucide-download" variant="ghost" size="sm" @click="downloadAttachment(att)">
                    {{ $t('common.download') }}
                  </UButton>
                </div>
                <div v-if="!invoice.attachments?.length" class="text-center py-4 text-(--ui-text-muted)">{{ $t('invoices.noAttachments') }}</div>
              </div>
            </UCard>
          </template>
        </UTabs>

        <!-- Payment Modal -->
        <InvoicesPaymentModal
          v-if="invoice"
          v-model:open="paymentModalOpen"
          :invoice="invoice"
          @recorded="refreshInvoiceData"
        />

        <!-- Email Modal -->
        <InvoicesEmailModal
          v-if="invoice"
          v-model:open="emailModalOpen"
          :invoice="invoice"
          @sent="refreshInvoiceData"
        />

        <!-- Issue Modal -->
        <SharedConfirmModal
          v-model:open="issueModalOpen"
          :title="$t('invoices.issueConfirmTitle')"
          :description="issueModalDescription"
          icon="i-lucide-file-check"
          :confirm-label="$t('invoices.issue')"
          :loading="issuing"
          @confirm="onIssue"
        >
          <InvoicesDetailContextBlock :invoice="invoice" />
        </SharedConfirmModal>

        <!-- Credit limit confirmation (partner rule) -->
        <SharedConfirmModal
          v-model:open="creditLimitModalOpen"
          :title="$t('partners.invoice.creditLimitTitle')"
          :description="creditLimitInfo ? $t('partners.invoice.creditLimit', { outstanding: creditLimitInfo.outstanding, total: creditLimitInfo.total, limit: creditLimitInfo.limit, currency: creditLimitInfo.currency }) : ''"
          icon="i-lucide-gauge"
          color="warning"
          :confirm-label="$t('invoices.issue')"
          :loading="issuing"
          @confirm="onCreditLimitConfirm"
        />

        <!-- Submit to SPV Modal -->
        <SharedConfirmModal
          v-model:open="submitModalOpen"
          :title="$t('invoices.submitConfirmTitle')"
          :description="$t('invoices.submitConfirmDescription')"
          icon="i-lucide-send"
          color="warning"
          :confirm-label="$t('invoices.submitToAnaf')"
          :loading="submitting"
          @confirm="onSubmit"
        >
          <InvoicesDetailContextBlock :invoice="invoice" />
          <div
            v-if="validationResult && validationResult.valid && !validationResult.errors.length"
            class="flex items-start gap-2.5 rounded-lg border border-success/25 bg-success/10 p-3 text-sm text-success"
          >
            <UIcon name="i-lucide-check" class="mt-0.5 size-4 shrink-0" />
            <p>{{ $t('invoices.validationPassed') }}</p>
          </div>
          <div class="flex items-start gap-2.5 rounded-lg border border-warning/25 bg-warning/10 p-3 text-sm text-warning">
            <UIcon name="i-lucide-alert-triangle" class="mt-0.5 size-4 shrink-0" />
            <p>{{ $t('invoices.submitConfirmWarning') }}</p>
          </div>
        </SharedConfirmModal>

        <!-- Mark Unpaid Modal -->
        <SharedConfirmModal
          v-model:open="markUnpaidModalOpen"
          :title="$t('invoices.markUnpaidConfirmTitle')"
          :description="$t('invoices.markUnpaidConfirmDescription')"
          icon="i-lucide-undo-2"
          color="warning"
          :confirm-label="$t('invoices.markUnpaid')"
          :loading="updatingPayment"
          @confirm="togglePayment"
        >
          <InvoicesDetailContextBlock :invoice="invoice" />
          <dl v-if="payments.length" class="rounded-lg border border-default px-3 py-1 text-sm">
            <div v-for="payment in payments" :key="payment.id" class="flex justify-between gap-4 py-1.5">
              <dt class="text-muted tabular-nums">{{ formatDate(payment.paymentDate) }} · {{ $t(`invoices.paymentMethods.${payment.paymentMethod}`) }}</dt>
              <dd class="tabular-nums text-muted line-through">{{ formatMoney(payment.amount, payment.currency) }}</dd>
            </div>
            <div class="mt-1 flex justify-between gap-4 border-t border-default py-2">
              <dt class="text-muted">{{ $t('invoices.detail.payments.balanceAfterReset') }}</dt>
              <dd class="tabular-nums font-semibold text-highlighted">{{ formatMoney(invoice.total, invoice.currency) }}</dd>
            </div>
          </dl>
        </SharedConfirmModal>

        <!-- Mark Paid Modal -->
        <SharedConfirmModal
          v-model:open="markPaidModalOpen"
          :title="$t('invoices.markPaid')"
          :description="$t('invoices.detail.payments.markPaidDescription')"
          icon="i-lucide-check"
          color="success"
          :confirm-label="$t('invoices.markPaid')"
          :loading="markingAsPaid"
          @confirm="quickMarkAsPaid"
        >
          <InvoicesDetailContextBlock :invoice="invoice" />
          <dl class="rounded-lg border border-default px-3 py-1 text-sm">
            <div class="flex justify-between gap-4 py-1.5">
              <dt class="text-muted">{{ $t('invoices.detail.payments.willRecord') }}</dt>
              <dd class="tabular-nums font-semibold text-highlighted">{{ formatMoney(invoice.balance, invoice.currency) }}</dd>
            </div>
            <div class="flex justify-between gap-4 py-1.5">
              <dt class="text-muted">{{ $t('invoices.paymentMethod') }}</dt>
              <dd class="font-semibold text-highlighted">{{ $t('invoices.paymentMethods.bank_transfer') }}</dd>
            </div>
            <div class="flex justify-between gap-4 py-1.5">
              <dt class="text-muted">{{ $t('invoices.paymentDate') }}</dt>
              <dd class="tabular-nums font-semibold text-highlighted">{{ formatDate(new Date().toISOString()) }}</dd>
            </div>
          </dl>
          <p class="text-sm text-muted">
            {{ $t('invoices.detail.payments.otherPayment') }}
            <UButton variant="link" class="p-0 align-baseline" @click="openPaymentFromMarkPaid">{{ $t('invoices.recordPayment') }}</UButton>
          </p>
        </SharedConfirmModal>

        <!-- Cancel Modal -->
        <UModal v-model:open="cancelModalOpen" :ui="{ footer: 'bg-muted/60' }">
          <template #header>
            <div class="flex items-center gap-3 min-w-0">
              <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-warning/10 text-warning">
                <UIcon name="i-lucide-ban" class="size-5" />
              </span>
              <h3 class="font-semibold text-highlighted">{{ $t('invoices.cancelInvoice') }}</h3>
            </div>
          </template>
          <template #body>
            <div class="space-y-4">
              <InvoicesDetailContextBlock :invoice="invoice" />

              <div v-if="Number(invoice.amountPaid) > 0 || invoice.anafUploadId" class="flex flex-wrap gap-1.5">
                <UBadge v-if="Number(invoice.amountPaid) > 0" color="success" variant="subtle">
                  {{ $t('invoices.amountPaid') }} {{ formatMoney(invoice.amountPaid, invoice.currency as any) }}
                </UBadge>
                <UBadge v-if="invoice.anafUploadId" color="info" variant="subtle" icon="i-lucide-cloud">
                  {{ $t('invoices.sentToAnaf') }}
                </UBadge>
              </div>

              <div class="flex gap-2.5 rounded-lg border border-warning/25 bg-warning/10 p-3 text-sm text-warning">
                <UIcon name="i-lucide-triangle-alert" class="mt-0.5 size-4 shrink-0" />
                <p>{{ $t('invoices.cancelWarning') }}</p>
              </div>

              <UFormField :label="$t('invoices.cancelReason')">
                <UTextarea v-model="cancelReason" :rows="3" class="w-full" :placeholder="$t('invoices.cancelReasonPlaceholder')" />
              </UFormField>
            </div>
          </template>
          <template #footer>
            <div class="flex w-full justify-end gap-2">
              <UButton variant="ghost" color="neutral" @click="cancelModalOpen = false">{{ $t('common.cancel') }}</UButton>
              <UButton color="warning" :loading="cancelling" @click="onCancel">
                {{ $t('invoices.cancelInvoice') }}
              </UButton>
            </div>
          </template>
        </UModal>

        <!-- Delete Modal -->
        <SharedConfirmModal
          v-model:open="deleteModalOpen"
          :title="$t('invoices.deleteInvoice')"
          :description="$t('invoices.deleteConfirmDescription')"
          icon="i-lucide-trash-2"
          color="error"
          :confirm-label="$t('common.delete')"
          :loading="deleting"
          @confirm="onDelete"
        >
          <InvoicesDetailContextBlock :invoice="invoice" />
        </SharedConfirmModal>

        <!-- PDF Preview Modal -->
        <UModal
          v-model:open="pdfModalOpen"
          fullscreen
          @after:leave="cleanupPdfPreview"
        >
          <template #content>
            <div class="flex flex-col h-screen">
              <div class="flex items-center justify-between p-4 border-b border-(--ui-border)">
                <h3 class="font-semibold">{{ $t('invoices.viewPdf') }}</h3>
                <div class="flex items-center gap-2">
                  <UButton icon="i-lucide-download" variant="ghost" size="sm" @click="downloadPdf">
                    {{ $t('invoices.downloadPdf') }}
                  </UButton>
                  <UButton icon="i-lucide-x" variant="ghost" size="sm" @click="pdfModalOpen = false" />
                </div>
              </div>
              <iframe
                v-if="pdfPreviewUrl"
                :src="pdfPreviewUrl"
                class="flex-1 w-full border-0"
              />
            </div>
          </template>
        </UModal>

        <!-- Manual Copy Link Modal -->
        <UModal v-model:open="manualCopyModalOpen">
          <template #header>
            <div class="flex items-center gap-2">
              <UIcon name="i-lucide-link" class="size-5 shrink-0 text-(--ui-primary)" />
              <h3 class="font-semibold">{{ $t('invoices.shareLinkReady') }}</h3>
            </div>
          </template>
          <template #body>
            <div class="space-y-3">
              <p class="text-sm text-(--ui-text-muted)">{{ $t('invoices.shareLinkManualCopy') }}</p>
              <div class="flex items-center gap-2">
                <code class="flex-1 rounded bg-(--ui-bg-elevated) px-3 py-2 font-mono text-xs break-all select-all">{{ manualCopyUrl }}</code>
                <UButton icon="i-lucide-copy" variant="ghost" size="sm" @click="copyToClipboard(manualCopyUrl).catch(() => {})" />
              </div>
            </div>
          </template>
          <template #footer>
            <div class="flex justify-end">
              <UButton @click="manualCopyModalOpen = false">{{ $t('common.close') }}</UButton>
            </div>
          </template>
        </UModal>

        <!-- Message to the issuer (SPV RASP) -->
        <UModal v-model:open="issuerMessageOpen">
          <template #header>
            <div class="flex items-center gap-2">
              <UIcon name="i-lucide-message-square-reply" class="size-5 shrink-0 text-(--ui-primary)" />
              <h3 class="font-semibold">{{ $t('invoices.issuerMessage.title') }}</h3>
            </div>
          </template>
          <template #body>
            <div class="space-y-3">
              <p class="text-sm text-(--ui-text-muted)">{{ $t('invoices.issuerMessage.description', { index: invoice.anafUploadId }) }}</p>
              <UTextarea
                v-model="issuerMessageText"
                :rows="5"
                :maxlength="4000"
                autoresize
                class="w-full"
                :placeholder="$t('invoices.issuerMessage.placeholder')"
              />
              <p class="text-xs text-(--ui-text-muted) text-right">{{ issuerMessageText.length }} / 4000</p>
            </div>
          </template>
          <template #footer>
            <div class="flex justify-end gap-2">
              <UButton variant="ghost" color="neutral" @click="issuerMessageOpen = false">{{ $t('common.cancel') }}</UButton>
              <UButton icon="i-lucide-send" :loading="sendingIssuerMessage" :disabled="!issuerMessageText.trim()" @click="sendIssuerMessage">{{ $t('invoices.issuerMessage.send') }}</UButton>
            </div>
          </template>
        </UModal>

        <!-- Edit Invoice Slideover -->
        <USlideover
          v-model:open="editSlideoverOpen"
          :ui="{ content: 'sm:max-w-2xl' }"
        >
          <template #header>
            <span class="text-lg font-semibold">{{ $t('invoices.editInvoice') }}</span>
          </template>
          <template #body>
            <InvoicesInvoiceForm
              v-if="editSlideoverOpen"
              :invoice="invoice"
              @saved="onEditSaved"
              @cancel="editSlideoverOpen = false"
            />
          </template>
        </USlideover>

        <!-- Refund Invoice Slideover -->
        <USlideover
          v-model:open="refundSlideoverOpen"
          :ui="{ content: 'sm:max-w-2xl' }"
        >
          <template #header>
            <span class="text-lg font-semibold">{{ $t('invoices.createRefund') }}</span>
          </template>
          <template #body>
            <InvoicesInvoiceForm
              v-if="refundSlideoverOpen"
              :refund-of="invoice.id"
              @saved="onRefundSaved"
              @cancel="refundSlideoverOpen = false"
            />
          </template>
        </USlideover>

        <!-- Copy Invoice Slideover -->
        <USlideover
          v-model:open="copySlideoverOpen"
          :ui="{ content: 'sm:max-w-2xl' }"
        >
          <template #header>
            <span class="text-lg font-semibold">{{ $t('invoices.copyInvoice') }}</span>
          </template>
          <template #body>
            <InvoicesInvoiceForm
              v-if="copySlideoverOpen"
              :copy-of="invoice.id"
              @saved="onCopySaved"
              @cancel="copySlideoverOpen = false"
            />
          </template>
        </USlideover>

      </div>

      <!-- Loading skeleton -->
      <div v-else class="space-y-6">
        <div class="flex items-center gap-3">
          <USkeleton class="size-8 rounded-lg shrink-0" />
          <USkeleton class="h-8 w-64" />
          <USkeleton class="h-6 w-20 rounded-full" />
          <USkeleton class="h-6 w-16 rounded-full" />
        </div>
        <div class="flex gap-2">
          <USkeleton class="h-9 w-32 rounded-lg" />
          <USkeleton class="h-9 w-28 rounded-lg" />
          <USkeleton class="h-9 w-24 rounded-lg" />
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
          <USkeleton class="h-24 rounded-lg" />
          <USkeleton class="h-24 rounded-lg" />
        </div>
        <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
          <USkeleton v-for="i in 8" :key="i" class="h-10 rounded" />
        </div>
        <USkeleton class="h-48 rounded-lg" />
      </div>

    </template>
  </UDashboardPanel>
</template>

<script setup lang="ts">
import type { BadgeColor } from '~/types/ui'
definePageMeta({ middleware: 'auth' })

const { t: $t, locale } = useI18n()
const route = useRoute()
const invoiceStore = useInvoiceStore()
const { get: apiGet, post: apiPost } = useApi()
const { formatMoney } = useMoney()
const { formatDate, formatDateTime, formatRelative } = useDate()
const { formatAndHighlight } = useXmlFormatter()

const invoice = ref<any>(null)

useHead({ title: computed(() => invoice.value ? `${$t('invoices.title')} ${invoice.value.number}` : $t('invoices.title')) })
const events = ref<any[]>([])
const webhookDeliveries = ref<any[]>([])
const loadingWebhooks = ref(false)
const retryingDeliveryId = ref<string | null>(null)
const webhooksLoaded = ref(false)
const xmlContent = ref<string | null>(null)
const loadingXml = ref(false)
const activeTab = ref('0')
const copied = ref(false)
const downloadingPdf = ref(false)
const viewingPdf = ref(false)
const pdfModalOpen = ref(false)
const pdfPreviewUrl = ref<string | null>(null)
const verifyingSignature = ref(false)
const signatureResult = ref<{ valid: boolean, message: string } | null>(null)
const updatingPayment = ref(false)
const paymentModalOpen = ref(false)
const payments = ref<any[]>([])
const emailModalOpen = ref(false)
const emailLogs = ref<any[]>([])
const issueModalOpen = ref(false)
// Partner rule: credit limit confirmation before issuing
const creditLimitModalOpen = ref(false)
const creditLimitAcknowledged = ref(false)
const creditLimitInfo = ref<{ outstanding: string, total: string, limit: string, projected: string, currency: string } | null>(null)
const issuing = ref(false)
const submitModalOpen = ref(false)
const markUnpaidModalOpen = ref(false)

// Message to the issuer of a received e-Factura (ANAF forwards it in SPV under the upload index)
const issuerMessageOpen = ref(false)
const issuerMessageText = ref('')
const sendingIssuerMessage = ref(false)
function openIssuerMessage() {
  issuerMessageText.value = ''
  issuerMessageOpen.value = true
}
async function sendIssuerMessage() {
  if (!invoice.value || !issuerMessageText.value.trim()) return
  sendingIssuerMessage.value = true
  try {
    await apiPost(`/v1/invoices/${invoice.value.id}/efactura-message`, { message: issuerMessageText.value.trim() })
    issuerMessageOpen.value = false
    useToast().add({ title: $t('invoices.issuerMessage.sent'), color: 'success' })
    await refreshInvoiceData()
  } catch (err: any) {
    const code = err?.data?.code
    const description = code === 'ANAF_TOKEN_REQUIRED'
      ? $t('invoices.issuerMessage.tokenRequired')
      : (err?.data?.error || err?.message || '')
    useToast().add({ title: $t('invoices.issuerMessage.failed'), description, color: 'error' })
  } finally {
    sendingIssuerMessage.value = false
  }
}
const submitting = ref(false)
const cancelModalOpen = ref(false)
const cancelling = ref(false)
const cancelReason = ref('')
const deleteModalOpen = ref(false)
const deleting = ref(false)
const editSlideoverOpen = ref(false)
const refundSlideoverOpen = ref(false)
const copySlideoverOpen = ref(false)
const stripeConnected = ref(false)
const creatingPaymentLink = ref(false)
const paymentLinkCopied = ref(false)
const manualCopyModalOpen = ref(false)
const manualCopyUrl = ref('')
const { copy: copyToClipboard } = useClipboard()
const validating = ref(false)
const validationResult = ref<any>(null)
const autoValidated = ref(false)
const markingAsPaid = ref(false)
const markPaidModalOpen = ref(false)

// Adjacent invoices for prev/next navigation
const adjacentInvoices = computed(() => {
  const items = invoiceStore.items
  const currentId = route.params.uuid as string
  const idx = items.findIndex(i => i.id === currentId)
  if (idx === -1) return { prev: null, next: null }
  return {
    prev: idx > 0 ? items[idx - 1] : null,
    next: idx < items.length - 1 ? items[idx + 1] : null,
  }
})

// Scheduled email is blocked when invoice was submitted to ANAF but not yet validated
const isEmailBlocked = computed(() => {
  if (!invoice.value?.scheduledEmailAt) return false
  return !!invoice.value.anafUploadId && invoice.value.status !== 'validated'
})

const reminderRemindersEnabled = computed(() => !!companyStore.currentCompany?.overdueRemindersEnabled)

const showOverdueReminders = computed(() => {
  const inv = invoice.value
  if (!inv || inv.direction !== 'outgoing' || ['draft', 'cancelled'].includes(inv.status)) return false
  return reminderRemindersEnabled.value || inv.lastOverdueReminderDays != null
})

const togglingReminders = ref(false)

async function toggleOverdueReminders() {
  togglingReminders.value = true
  const enable = !!invoice.value.overdueRemindersDisabled
  const result = await invoiceStore.setOverdueReminders(route.params.uuid as string, enable)
  togglingReminders.value = false
  if (result) {
    invoice.value = { ...invoice.value, ...result }
    useToast().add({ title: enable ? $t('invoices.overdueReminders.turnedOn') : $t('invoices.overdueReminders.turnedOff'), color: 'success' })
  }
  else {
    useToast().add({ title: $t('invoices.updateError'), description: invoiceStore.error || undefined, color: 'error' })
  }
}

async function cancelScheduledEmail() {
  try {
    const { post } = useApi()
    await post(`/v1/invoices/${route.params.uuid}/cancel-scheduled-email`)
    invoice.value.scheduledEmailAt = null
    useToast().add({ title: $t('invoices.cancelScheduledEmailSuccess'), color: 'success' })
  } catch {
    useToast().add({ title: $t('invoices.updateError'), color: 'error' })
  }
}

function localizeValidationMessage(message: string): string {
  const hashIndex = message.indexOf('#')
  if (hashIndex === -1) return message
  const parts = [message.substring(0, hashIndex).trim(), message.substring(hashIndex + 1).trim()]
  return (locale.value === 'en' ? parts[1] : parts[0]) ?? message
}

const downloadMenuItems = computed(() => {
  const items: any[] = [
    { label: $t('invoices.viewPdf'), icon: 'i-lucide-eye', onSelect: () => viewPdf() },
    { label: $t('invoices.downloadPdf'), icon: 'i-lucide-download', onSelect: () => downloadPdf() },
    { label: $t('invoices.downloadXml'), icon: 'i-lucide-file-code', onSelect: () => downloadXml() },
  ]
  if (invoice.value?.status === 'validated') {
    items.push({ label: $t('invoices.downloadSignature'), icon: 'i-lucide-file-check', onSelect: () => downloadSignature() })
  }
  return [items]
})

const moreActionsItems = computed(() => {
  const editGroup: any[] = []
  const statusGroup: any[] = []
  const dangerGroup: any[] = []

  // Edit
  if (invoice.value && invoice.value.status !== 'cancelled' && invoice.value.status !== 'sent_to_provider' && (!invoice.value.anafUploadId || invoice.value.status === 'rejected')) {
    editGroup.push({ label: $t('common.edit'), icon: 'i-lucide-pencil', onSelect: () => openEditSlideover() })
    // Resync receiver data from the client profile (e.g. corrected CUI)
    if (invoice.value.client) {
      editGroup.push({ label: $t('invoices.syncClientData'), icon: 'i-lucide-refresh-cw', onSelect: () => syncClientData() })
    }
  }

  // Copy
  editGroup.push({ label: $t('common.copy'), icon: 'i-lucide-copy', onSelect: () => openCopySlideover() })

  // Storno
  if (invoice.value && ['issued', 'sent_to_provider', 'validated', 'synced'].includes(invoice.value.status) && invoice.value.direction === 'outgoing' && !invoice.value.cancelledAt && !invoice.value.parentDocumentId && !invoice.value.refundInvoices?.length) {
    statusGroup.push({ label: $t('invoices.stornoInvoice'), icon: 'i-lucide-file-minus', onSelect: () => openRefundSlideover() })
  }

  // Cancel (hide if already uploaded to ANAF)
  if (invoice.value && ((invoice.value.status === 'draft') || (invoice.value.status === 'issued' && !invoice.value.cancelledAt && !invoice.value.anafUploadId))) {
    dangerGroup.push({ label: $t('invoices.cancelInvoice'), icon: 'i-lucide-ban', onSelect: () => { cancelModalOpen.value = true } })
  }

  // Delete (draft only)
  if (invoice.value && invoice.value.status === 'draft') {
    dangerGroup.push({ label: $t('invoices.deleteInvoice'), icon: 'i-lucide-trash-2', color: 'error', onSelect: () => { deleteModalOpen.value = true } })
  }

  const items: any[][] = []
  if (editGroup.length) items.push(editGroup)
  if (statusGroup.length) items.push(statusGroup)
  if (dangerGroup.length) items.push(dangerGroup)
  return items
})



const companyStore = useCompanyStore()

const isOverdue = computed(() => {
  if (!invoice.value?.dueDate || invoice.value.paidAt) return false
  return new Date(invoice.value.dueDate) < new Date()
})

const isRoClient = computed(() => {
  const country = invoice.value?.client?.country
  return !country || country === 'RO'
})

const issueModalDescription = computed(() => {
  const base = $t('invoices.issueConfirmDescription')
  if (!isRoClient.value) return base
  const delayHours = companyStore.currentCompany?.efacturaDelayHours
  if (delayHours) {
    const label = delayHours < 24
      ? $t('companies.efacturaDelayOptions.2')
      : $t('companies.efacturaDelayOptions.' + delayHours)
    return `${base}\n\n${$t('invoices.autoSubmitAfter', { delay: label })}`
  }
  return base
})

const tabs = computed(() => {
  const t: { label: string, slot: string, badge?: number }[] = [
    { label: $t('invoices.details'), slot: 'details' },
    { label: $t('invoices.payments'), slot: 'payments', badge: payments.value.length || undefined },
    { label: $t('invoices.emails'), slot: 'emails', badge: emailLogs.value.length || undefined },
    { label: 'XML', slot: 'xml' },
    { label: $t('invoices.events'), slot: 'events' },
    { label: $t('invoices.webhooks'), slot: 'webhooks', badge: webhooksLoaded.value ? (webhookDeliveries.value.length || undefined) : undefined },
  ]
  if (invoice.value?.attachments?.length) {
    t.push({ label: $t('invoices.attachments'), slot: 'attachments', badge: invoice.value.attachments.length })
  }
  return t
})

// ── Header figures ──────────────────────────────────────────────────
const daysOverdue = computed(() => {
  if (!isOverdue.value) return 0
  return Math.max(1, Math.floor((Date.now() - new Date(invoice.value.dueDate).getTime()) / 86400000))
})

const canRecordPayment = computed(() => {
  const inv = invoice.value
  return !!inv && inv.status !== 'draft' && inv.status !== 'cancelled' && !inv.paidAt && Number(inv.total) >= 0
})

const canContactClient = computed(() => {
  const inv = invoice.value
  return !!inv && inv.direction === 'outgoing' && !['draft', 'cancelled'].includes(inv.status)
})

const showEfactura = computed(() => !!invoice.value && (isRoClient.value || !!invoice.value.anafUploadId))

const summaryItems = computed(() => {
  const inv = invoice.value
  if (!inv) return []
  const cur = inv.currency
  const total = Number(inv.total)
  const paid = Number(inv.amountPaid)
  const balance = Number(inv.balance)
  const percent = total > 0 ? Math.min(100, Math.round((paid / total) * 100)) : 0

  type Tone = 'default' | 'primary' | 'success' | 'warning' | 'error'
  const items: { label: string, value: string, tone?: Tone, hint?: string, progress?: number }[] = [
    {
      label: $t('invoices.total'),
      value: formatMoney(inv.total, cur),
      hint: $t('invoices.detail.vatBreakdown', { net: formatMoney(inv.subtotal, cur), vat: formatMoney(inv.vatTotal, cur) }),
    },
    {
      label: $t('invoices.amountPaid'),
      value: formatMoney(inv.amountPaid, cur),
      tone: paid > 0 ? 'success' : 'default',
      hint: $t('invoices.detail.paidHint', { count: payments.value.length, percent }),
      progress: percent,
    },
    {
      label: $t('invoices.balance'),
      value: formatMoney(inv.balance, cur),
      tone: balance > 0 ? (isOverdue.value ? 'error' : 'warning') : 'success',
      hint: balance > 0
        ? (inv.direction === 'incoming' ? $t('invoices.detail.balanceHintIncoming') : $t('invoices.detail.balanceHintOutgoing'))
        : $t('documentStatus.paid'),
    },
    {
      label: $t('invoices.dueDate'),
      value: formatDate(inv.dueDate) || '-',
      tone: isOverdue.value ? 'error' : 'default',
      hint: inv.paidAt
        ? $t('invoices.detail.paidOn', { date: formatDate(inv.paidAt) })
        : (isOverdue.value ? $t('invoices.detail.overdueBy', { days: daysOverdue.value }, daysOverdue.value) : undefined),
    },
  ]

  if (showEfactura.value) {
    const known = ['validated', 'rejected', 'sent_to_provider', 'synced'].includes(inv.status)
    const tone: Tone = inv.status === 'validated' ? 'success' : inv.status === 'rejected' ? 'error' : inv.status === 'sent_to_provider' ? 'warning' : 'default'
    items.push({
      label: 'e-Factura',
      value: known ? $t(`documentStatus.${inv.status}`) : $t('invoices.detail.efacturaNotSent'),
      tone,
      hint: inv.anafUploadId
        ? $t('invoices.detail.uploadIndexHint', { index: inv.anafUploadId })
        : (inv.scheduledSendAt ? $t('invoices.detail.stepScheduled', { date: formatDateTime(inv.scheduledSendAt) }) : undefined),
    })
  }
  return items
})

// ── Seller and buyer rows ───────────────────────────────────────────
interface PartyRow { label: string, value: string, mono?: boolean }

function partyRows(cif: string, src: any | null): PartyRow[] {
  const rows: PartyRow[] = [{ label: 'CIF', value: cif || '-' }]
  if (!src) return rows
  const place = [src.city, src.county].filter(Boolean).join(', ')
  const extra: PartyRow[] = [
    { label: $t('clients.registrationNumber'), value: src.registrationNumber },
    { label: $t('common.address'), value: src.address },
    { label: $t('common.city'), value: place },
    { label: $t('common.email'), value: src.email },
    { label: $t('common.phone'), value: src.phone },
    { label: $t('clients.bankAccount'), value: src.bankAccount, mono: true },
    { label: $t('clients.bankName'), value: src.bankName },
  ]
  return rows.concat(extra.filter(r => !!r.value))
}

const sellerRows = computed<PartyRow[]>(() => {
  const inv = invoice.value
  if (!inv) return []
  const cif = formatCif(
    inv.senderCif || inv.supplier?.cif || inv.supplier?.registrationNumber,
    inv.direction === 'outgoing' ? companyStore.currentCompany?.vatPayer : inv.supplier?.isVatPayer,
  )
  return partyRows(cif, inv.supplier && inv.direction === 'incoming' ? inv.supplier : null)
})

const buyerRows = computed<PartyRow[]>(() => {
  const inv = invoice.value
  if (!inv) return []
  const snap = inv.buyerSnapshot
  const cif = formatCif(
    inv.receiverCif || snap?.cui || snap?.registrationNumber,
    snap ? snap.isVatPayer : (inv.direction === 'outgoing' ? inv.client?.isVatPayer : companyStore.currentCompany?.vatPayer),
  )
  // The snapshot taken at issue wins over the client record, which may have changed since.
  return partyRows(cif, snap || (inv.client && inv.direction === 'outgoing' ? inv.client : null))
})

// ── Document details (side column) ──────────────────────────────────
const documentRows = computed(() => {
  const inv = invoice.value
  if (!inv) return []
  const rows: { label: string, value: string, tone?: string }[] = [
    { label: $t('invoices.issueDate'), value: formatDate(inv.issueDate) },
    { label: $t('invoices.dueDate'), value: formatDate(inv.dueDate) || '-', tone: isOverdue.value ? 'text-error' : undefined },
    { label: $t('invoices.currency'), value: inv.currency },
  ]
  if (inv.currency !== 'RON' && Number(inv.exchangeRate) > 0) rows.push({ label: $t('invoices.exchangeRate'), value: `1 ${inv.currency} = ${inv.exchangeRate} RON` })
  if (inv.invoiceTypeCode) rows.push({ label: $t('invoices.invoiceTypeCode'), value: $t(`invoiceTypeCodes.${inv.invoiceTypeCode}`) })
  if (inv.paidAt) rows.push({ label: $t('invoices.paidAt'), value: formatDate(inv.paidAt) })
  if (inv.paymentMethod) rows.push({ label: $t('invoices.paymentMethod'), value: $t(`invoices.paymentMethods.${inv.paymentMethod}`) })
  if (inv.paymentTerms) rows.push({ label: $t('invoices.paymentTerms'), value: inv.paymentTerms })
  if (inv.deliveryLocation) rows.push({ label: $t('invoices.deliveryLocation'), value: inv.deliveryLocation })
  if (inv.projectReference) rows.push({ label: $t('invoices.projectReference'), value: inv.projectReference })
  return rows
})

const { unitLabel } = useUnitLabel()

// Figures sit on the right so the decimals line up down the column.
const numericColumn = { meta: { class: { th: 'text-right', td: 'text-right tabular-nums' } } }
const lineColumns = [
  { accessorKey: 'description', header: $t('invoices.lineDescription') },
  { accessorKey: 'quantity', header: $t('invoices.quantity'), ...numericColumn },
  { accessorKey: 'unitOfMeasure', header: $t('invoices.unit') },
  { accessorKey: 'unitPrice', header: $t('invoices.unitPrice'), ...numericColumn },
  { accessorKey: 'vatRate', header: 'TVA %', ...numericColumn },
  { accessorKey: 'vatAmount', header: $t('invoices.vatTotal'), ...numericColumn },
  { accessorKey: 'lineTotal', header: $t('invoices.total'), meta: { class: { th: 'text-right', td: 'text-right tabular-nums font-semibold text-highlighted' } } },
]


const highlightedXml = computed(() => {
  if (!xmlContent.value) return ''
  return formatAndHighlight(xmlContent.value)
})

const statusIconMap: Record<string, string> = {
  synced: 'i-lucide-refresh-cw',
  validated: 'i-lucide-check-circle',
  rejected: 'i-lucide-x-circle',
  sent_to_provider: 'i-lucide-send',
  draft: 'i-lucide-file-edit',
  issued: 'i-lucide-file-check',
  paid: 'i-lucide-banknote',
  cancelled: 'i-lucide-ban',
}

function getEventTitle(event: any): string {
  const meta = event.metadata
  if (meta?.action === 'created') return $t('invoices.eventCreated')
  if (meta?.action === 'created_from_recurring') return $t('invoices.eventCreatedFromRecurring')
  if (meta?.action === 'submitted') return $t('invoices.eventSubmitted')
  if (meta?.action === 'cancelled') return $t('invoices.eventCancelled')
  if (meta?.action === 'submitted_to_anaf') return $t('invoices.eventSentToAnaf')
  if (meta?.action === 'synced_from_anaf') return $t('invoices.eventSyncedFromAnaf')
  if (meta?.action === 'anaf_validated') return $t('invoices.eventAnafValidated')
  if (meta?.action === 'anaf_rejected') return $t('invoices.eventAnafRejected')
  if (meta?.action === 'payment_recorded') return $t('invoices.eventPaymentRecorded')
  if (meta?.action === 'payment_deleted') return $t('invoices.eventPaymentDeleted')
  if (meta?.action === 'all_payments_deleted') return $t('invoices.eventAllPaymentsDeleted')
  if (meta?.action === 'refunded') return $t('invoices.eventRefunded')
  if (meta?.action === 'storno_created') return $t('invoices.eventStornoCreated')
  if (meta?.action === 'refund_issued') return $t('invoices.eventRefundIssued')
  if (meta?.action === 'restored') return $t('invoices.eventRestored')
  if (event.previousStatus) {
    return `${$t(`documentStatus.${event.previousStatus}`)} → ${$t(`documentStatus.${event.newStatus}`)}`
  }
  return $t(`documentStatus.${event.newStatus}`)
}

function getEventDetail(event: any): string | null {
  const meta = event.metadata
  if (!meta) return null
  if (meta.action === 'cancelled' && meta.reason) return meta.reason
  if (meta.action === 'anaf_rejected' && meta.error) return meta.error
  if (meta.action === 'submitted' && meta.scheduledSendAt) {
    return $t('invoices.scheduledSendAt', { date: formatDateTime(meta.scheduledSendAt) })
  }
  if (meta.action === 'issued' && meta.scheduledSendAt) {
    return $t('invoices.scheduledSendAt', { date: formatDateTime(meta.scheduledSendAt) })
  }
  if (meta.action === 'created_from_recurring' && meta.recurringInvoiceReference) {
    return meta.recurringInvoiceReference
  }
  return null
}

const timelineItems = computed(() => {
  return events.value.map((event: any) => {
    const title = getEventTitle(event)
    const detail = getEventDetail(event)

    const parts: string[] = [formatDateTime(event.createdAt)]
    if (event.createdBy) parts.push(event.createdBy)
    if (detail) parts.push(detail)

    return {
      title,
      description: parts.join(' · '),
      icon: statusIconMap[event.newStatus] || 'i-lucide-circle',
    }
  })
})

function directionColor(dir: string): BadgeColor { return dir === 'incoming' ? 'info' : 'success' }
function statusColor(status: string): BadgeColor {
  const map: Record<string, BadgeColor> = { draft: 'neutral', issued: 'info', synced: 'info', validated: 'success', rejected: 'error', sent_to_provider: 'warning', cancelled: 'neutral', refund: 'warning', refunded: 'warning' }
  return map[status] || 'neutral'
}

const signatureIcon = computed(() => {
  if (signatureResult.value?.valid) return 'i-lucide-shield-check'
  if (signatureResult.value && !signatureResult.value.valid) return 'i-lucide-shield-x'
  return 'i-lucide-shield'
})

const signatureColor = computed(() => {
  if (signatureResult.value?.valid) return 'success' as const
  if (signatureResult.value && !signatureResult.value.valid) return 'error' as const
  return 'neutral' as const
})

const signatureLabel = computed(() => {
  if (signatureResult.value?.valid) return $t('invoices.signatureValid')
  if (signatureResult.value && !signatureResult.value.valid) return $t('invoices.signatureInvalid')
  return $t('invoices.verifySignature')
})

function openEditSlideover() {
  editSlideoverOpen.value = true
}

function openRefundSlideover() {
  refundSlideoverOpen.value = true
}

function openCopySlideover() {
  copySlideoverOpen.value = true
}

async function onCopySaved(newInvoice: any, _validation: any) {
  copySlideoverOpen.value = false
  useToast().add({
    title: $t('invoices.createSuccess'),
    color: 'success',
    icon: 'i-lucide-check',
  })
  navigateTo(`/invoices/${newInvoice.id}`)
}

async function onEditSaved(_invoice: any, validation: any) {
  editSlideoverOpen.value = false
  useToast().add({
    title: $t('invoices.updateSuccess'),
    color: 'success',
    icon: 'i-lucide-check',
  })
  await refreshInvoiceData()
  // Use validation from save response directly (no need to re-validate)
  if (validation) {
    validationResult.value = validation
    autoValidated.value = true
  }
}

async function syncClientData() {
  try {
    await apiPost(`/v1/invoices/${route.params.uuid}/sync-client`)
    useToast().add({
      title: $t('invoices.syncClientDataSuccess'),
      color: 'success',
      icon: 'i-lucide-check',
    })
    await refreshInvoiceData()
  }
  catch (e: any) {
    useToast().add({
      title: e?.data?.error || $t('invoices.syncClientDataError'),
      color: 'error',
      icon: 'i-lucide-x',
    })
  }
}

async function onRefundSaved(newInvoice: any, _validation: any) {
  refundSlideoverOpen.value = false
  useToast().add({
    title: $t('invoices.createSuccess'),
    color: 'success',
    icon: 'i-lucide-check',
  })
  navigateTo(`/invoices/${newInvoice.id}`)
}

async function copyPaymentLink() {
  if (!invoice.value) return
  creatingPaymentLink.value = true

  try {
    // Check for existing active share link first
    const response = await apiGet<any>(`/v1/invoices/${route.params.uuid}/share-links`)
    const links = Array.isArray(response) ? response : []
    let url: string | null = null

    const activeLink = links.find((l: any) => l.isValid)
    if (activeLink) {
      url = activeLink.url
    } else {
      // Create a new share link (payment auto-enabled by backend if Connect is active)
      const newLink = await apiPost<{ url: string }>(`/v1/invoices/${route.params.uuid}/share-links`, {})
      url = newLink.url
    }

    if (url) {
      try {
        await copyToClipboard(url)
        paymentLinkCopied.value = true
        setTimeout(() => { paymentLinkCopied.value = false }, 2000)
      } catch {
        // Clipboard failed — show modal for manual copy
        manualCopyUrl.value = url
        manualCopyModalOpen.value = true
      }
    }
  } catch (err) {
    console.error('copyPaymentLink failed:', err)
    useToast().add({ title: $t('invoices.shareLinkError'), color: 'error' })
  } finally {
    creatingPaymentLink.value = false
  }
}

async function togglePayment() {
  if (!invoice.value) return
  updatingPayment.value = true
  const ok = await invoiceStore.deleteAllPayments(route.params.uuid as string)
  if (ok) {
    markUnpaidModalOpen.value = false
    await refreshInvoiceData()
    useToast().add({ title: $t('invoices.paymentUpdated'), color: 'success' })
  }
  else {
    useToast().add({ title: invoiceStore.error || $t('invoices.paymentError'), color: 'error' })
  }
  updatingPayment.value = false
}

async function quickMarkAsPaid() {
  if (!invoice.value) return
  markingAsPaid.value = true
  const result = await invoiceStore.recordPayment(route.params.uuid as string, {
    amount: invoice.value.balance,
    paymentMethod: 'bank_transfer',
  })
  if (result) {
    markPaidModalOpen.value = false
    await refreshInvoiceData()
    useToast().add({ title: $t('invoices.paymentUpdated'), color: 'success', icon: 'i-lucide-check' })
  } else {
    useToast().add({ title: invoiceStore.error || $t('invoices.paymentError'), color: 'error' })
  }
  markingAsPaid.value = false
}

function openPaymentFromMarkPaid() {
  markPaidModalOpen.value = false
  paymentModalOpen.value = true
}

async function autoValidate() {
  validating.value = true
  validationResult.value = null
  const result = await invoiceStore.validateInvoice(route.params.uuid as string, 'full')
  validating.value = false
  if (result) {
    validationResult.value = result
  }
  return result
}

async function onIssue() {
  issuing.value = true
  issueModalOpen.value = false

  // Auto-validate before issuing
  const validation = await autoValidate()
  if (!validation?.valid) {
    issuing.value = false
    useToast().add({
      title: $t('invoices.validationFailed'),
      description: $t('invoices.fixErrorsBeforeSubmit'),
      color: 'error',
      icon: 'i-lucide-circle-x',
    })
    return
  }

  // Partner rule: credit limit → confirmation before issuing (the API only warns)
  if (!creditLimitAcknowledged.value && (invoice.value?.client as any)?.creditLimit) {
    const projected = await projectedClientBalance()
    if (projected && Number(projected.projected) > Number(projected.limit)) {
      issuing.value = false
      creditLimitInfo.value = projected
      creditLimitModalOpen.value = true
      return
    }
  }
  creditLimitAcknowledged.value = false

  const result = await invoiceStore.issueInvoice(route.params.uuid as string)
  issuing.value = false
  if (result) {
    if (result.warning?.code === 'credit_limit_exceeded') {
      useToast().add({ title: $t('partners.invoice.creditLimitExceeded'), description: result.warning.message, color: 'warning', icon: 'i-lucide-gauge' })
    }
    const description = result.scheduledSendAt
      ? $t('invoices.scheduledSendAt', { date: formatDateTime(result.scheduledSendAt) })
      : undefined
    useToast().add({
      title: $t('invoices.issueSuccess'),
      description,
      color: 'success',
      icon: 'i-lucide-file-check',
    })
    await refreshInvoiceData()
  }
  else {
    useToast().add({ title: $t('invoices.issueError'), description: invoiceStore.error || undefined, color: 'error' })
  }
}

async function projectedClientBalance() {
  const client = invoice.value?.client as any
  if (!client?.id || !client.creditLimit) return null
  try {
    const { get } = useApi()
    const statement = await get<any>(`/v1/clients/${client.id}/statement`)
    const currency = statement?.currency || 'RON'
    let total = Number(invoice.value?.total || 0)
    if (invoice.value?.currency && invoice.value.currency !== currency) {
      const rate = Number((invoice.value as any).exchangeRate || 0)
      if (!rate) return null
      total = total * rate
    }
    const outstanding = Number(statement?.balance || 0)
    return {
      outstanding: outstanding.toFixed(2),
      total: total.toFixed(2),
      limit: Number(client.creditLimit).toFixed(2),
      projected: (outstanding + total).toFixed(2),
      currency,
    }
  }
  catch {
    return null
  }
}

function onCreditLimitConfirm() {
  creditLimitModalOpen.value = false
  creditLimitAcknowledged.value = true
  onIssue()
}

async function onSubmit() {
  submitting.value = true
  submitModalOpen.value = false

  // Auto-validate before submitting to ANAF
  const validation = await autoValidate()
  if (!validation?.valid) {
    submitting.value = false
    useToast().add({
      title: $t('invoices.validationFailed'),
      description: $t('invoices.fixErrorsBeforeSubmit'),
      color: 'error',
      icon: 'i-lucide-circle-x',
    })
    return
  }

  const result = await invoiceStore.submitInvoice(route.params.uuid as string)
  submitting.value = false
  if (result) {
    useToast().add({
      title: $t('invoices.submitSuccess'),
      color: 'success',
      icon: 'i-lucide-send',
    })
    await refreshInvoiceData()
  }
  else {
    useToast().add({
      title: $t('invoices.submitError'),
      description: invoiceStore.error || undefined,
      color: 'error',
      icon: 'i-lucide-circle-x',
    })
  }
}

async function onCancel() {
  cancelling.value = true
  const result = await invoiceStore.cancelInvoice(route.params.uuid as string, cancelReason.value || undefined)
  cancelling.value = false
  if (result) {
    cancelModalOpen.value = false
    cancelReason.value = ''
    useToast().add({ title: $t('invoices.cancelSuccess'), color: 'success' })
    await refreshInvoiceData()
  }
  else {
    useToast().add({ title: $t('invoices.cancelError'), color: 'error' })
  }
}

async function onDelete() {
  deleting.value = true
  const ok = await invoiceStore.deleteInvoice(route.params.uuid as string)
  deleting.value = false
  if (ok) {
    deleteModalOpen.value = false
    useToast().add({ title: $t('invoices.deleteSuccess'), color: 'success' })
    navigateTo('/invoices')
  }
  else {
    useToast().add({ title: $t('invoices.deleteError'), color: 'error' })
  }
}

async function downloadAttachment(att: any) {
  const { apiFetch } = useApi()
  try {
    const blob = await apiFetch<Blob>(`/v1/invoices/${route.params.uuid}/attachments/${att.id}`, {
      responseType: 'blob',
    })
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = att.filename
    a.click()
    URL.revokeObjectURL(url)
  }
  catch {
    useToast().add({ title: $t('invoices.downloadAttachment') + ' failed', color: 'error' })
  }
}

function formatSize(bytes: number): string {
  if (bytes < 1024) return `${bytes} B`
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`
  return `${(bytes / (1024 * 1024)).toFixed(1)} MB`
}

async function verifySignature() {
  const { post } = useApi()
  verifyingSignature.value = true
  try {
    const result = await post<{ valid: boolean, message: string }>(`/v1/invoices/${route.params.uuid}/verify-signature`)
    signatureResult.value = result
    useToast().add({
      title: result.valid ? $t('invoices.signatureValid') : $t('invoices.signatureInvalid'),
      color: result.valid ? 'success' : 'error',
    })
  } catch {
    signatureResult.value = { valid: false, message: '' }
    useToast().add({ title: $t('invoices.noSignature'), color: 'warning' })
  } finally {
    verifyingSignature.value = false
  }
}

async function downloadXml() {
  const { get } = useApi()
  try {
    const xml = await get<string>(`/v1/invoices/${route.params.uuid}/xml`)
    const blob = new Blob([xml], { type: 'application/xml' })
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = `invoice-${invoice.value?.number || 'download'}.xml`
    a.click()
    URL.revokeObjectURL(url)
  } catch {
    useToast().add({ title: $t('invoices.noXml'), color: 'error' })
  }
}

async function downloadSignature() {
  const { get } = useApi()
  try {
    const xml = await get<string>(`/v1/invoices/${route.params.uuid}/signature`)
    const blob = new Blob([xml], { type: 'application/xml' })
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = `signature-${invoice.value?.number || 'download'}.xml`
    a.click()
    URL.revokeObjectURL(url)
  } catch {
    useToast().add({ title: $t('invoices.noSignature'), color: 'warning' })
  }
}

async function downloadAnafResponse() {
  const { get } = useApi()
  try {
    const data = await get<Blob>(`/v1/invoices/${route.params.uuid}/anaf-response`, { responseType: 'blob' })
    const url = URL.createObjectURL(data)
    const a = document.createElement('a')
    a.href = url
    a.download = `anaf-response-${invoice.value?.number || 'download'}.zip`
    a.click()
    URL.revokeObjectURL(url)
  } catch {
    useToast().add({ title: $t('invoices.anafResponseUnavailable'), color: 'error' })
  }
}

function cleanupPdfPreview() {
  if (pdfPreviewUrl.value) {
    URL.revokeObjectURL(pdfPreviewUrl.value)
    pdfPreviewUrl.value = null
  }
}

async function viewPdf() {
  const { apiFetch } = useApi()
  viewingPdf.value = true
  try {
    const blob = await apiFetch<Blob>(`/v1/invoices/${route.params.uuid}/pdf`, {
      responseType: 'blob',
    })

    if (blob instanceof Blob && blob.type === 'application/json') {
      useToast().add({
        title: $t('invoices.pdfGenerating'),
        description: $t('invoices.pdfGeneratingDescription'),
        icon: 'i-lucide-loader-2',
        color: 'info',
      })
      return
    }

    if (pdfPreviewUrl.value) {
      URL.revokeObjectURL(pdfPreviewUrl.value)
    }
    pdfPreviewUrl.value = URL.createObjectURL(blob)
    pdfModalOpen.value = true
  } catch {
    useToast().add({ title: $t('invoices.pdfError'), color: 'error' })
  } finally {
    viewingPdf.value = false
  }
}

async function downloadPdf() {
  const { apiFetch } = useApi()
  downloadingPdf.value = true
  try {
    const blob = await apiFetch<Blob>(`/v1/invoices/${route.params.uuid}/pdf`, {
      responseType: 'blob',
    })

    // Backend returns JSON with 202 when PDF is being generated asynchronously
    if (blob instanceof Blob && blob.type === 'application/json') {
      useToast().add({
        title: $t('invoices.pdfGenerating'),
        description: $t('invoices.pdfGeneratingDescription'),
        icon: 'i-lucide-loader-2',
        color: 'info',
      })
      return
    }

    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = `invoice-${invoice.value?.number || 'download'}.pdf`
    a.click()
    URL.revokeObjectURL(url)
  } catch {
    useToast().add({ title: $t('invoices.pdfError'), color: 'error' })
  } finally {
    downloadingPdf.value = false
  }
}

async function copyXml() {
  if (!xmlContent.value) return
  try {
    await navigator.clipboard.writeText(xmlContent.value)
    copied.value = true
    setTimeout(() => { copied.value = false }, 2000)
  } catch {
    useToast().add({ title: 'Copy failed', color: 'error' })
  }
}

async function fetchXmlContent() {
  loadingXml.value = true
  try {
    const { get } = useApi()
    xmlContent.value = await get<string>(`/v1/invoices/${route.params.uuid}/xml`)
  } catch {
    xmlContent.value = null
  } finally {
    loadingXml.value = false
  }
}

async function fetchWebhookDeliveries() {
  loadingWebhooks.value = true
  try {
    const { get } = useApi()
    const res = await get<{ data: any[], meta: { total: number } }>(
      `/v1/invoices/${route.params.uuid}/webhook-deliveries?limit=50`,
    )
    webhookDeliveries.value = res?.data ?? []
    webhooksLoaded.value = true
  } catch {
    webhookDeliveries.value = []
    webhooksLoaded.value = true
  } finally {
    loadingWebhooks.value = false
  }
}

async function retryWebhookDelivery(delivery: any) {
  if (!delivery?.endpoint?.id) return
  retryingDeliveryId.value = delivery.id
  try {
    const { post } = useApi()
    await post(`/v1/webhooks/${delivery.endpoint.id}/deliveries/${delivery.id}/retry`)
    useToast().add({ title: $t('invoices.webhookRetryQueued'), color: 'success' })
    // Give the worker a moment to pick it up, then refresh.
    setTimeout(() => { fetchWebhookDeliveries() }, 800)
  } catch (err: any) {
    useToast().add({
      title: $t('invoices.webhookRetryFailed'),
      description: err?.data?.error ?? err?.message ?? '',
      color: 'error',
    })
  } finally {
    retryingDeliveryId.value = null
  }
}

// Lazy-load on tab switch. The XML tab was the only lazy tab; add the
// webhooks tab (slot index 5) to that list so we only hit the backend when
// the user actually opens it.
watch(activeTab, (newTab) => {
  if (newTab === '3' && xmlContent.value === null && !loadingXml.value) {
    fetchXmlContent()
  }
  if (newTab === '5' && !webhooksLoaded.value && !loadingWebhooks.value) {
    fetchWebhookDeliveries()
  }
})

async function refreshInvoiceData() {
  const uuid = route.params.uuid as string
  const [inv, evts, pmts, logs] = await Promise.all([
    invoiceStore.fetchInvoice(uuid),
    invoiceStore.fetchInvoiceEvents(uuid),
    invoiceStore.fetchPayments(uuid),
    invoiceStore.fetchEmailLogs(uuid),
  ])
  invoice.value = inv
  events.value = evts
  payments.value = pmts
  emailLogs.value = logs

  // Invalidate cached XML so it's re-fetched when the XML tab is viewed
  xmlContent.value = null
  if (activeTab.value === '3') {
    fetchXmlContent()
  }

  // If the user is sitting on the webhooks tab when realtime pushes an
  // update, re-fetch the deliveries so retried rows show up. Otherwise
  // just invalidate the cache; the tab watcher will refetch on next open.
  webhooksLoaded.value = false
  webhookDeliveries.value = []
  if (activeTab.value === '5') {
    fetchWebhookDeliveries()
  }
}

const invoiceRealtime = useInvoiceRealtime(() => refreshInvoiceData())

onMounted(async () => {
  await refreshInvoiceData()

  // Stripe Connect status from company store (no extra API call)
  const sc = useCompanyStore().currentCompany?.stripeConnect
  stripeConnected.value = !!sc?.connected && sc?.chargesEnabled !== false

  // Restore persisted signature verification result
  if (invoice.value?.signatureValid !== null && invoice.value?.signatureValid !== undefined) {
    signatureResult.value = { valid: invoice.value.signatureValid, message: '' }
  }

  // Auto-validate draft invoices on load
  if (invoice.value?.status === 'draft' && !autoValidated.value) {
    autoValidated.value = true
    autoValidate()
  }

  invoiceRealtime.start()
})

onUnmounted(() => {
  invoiceRealtime.stop()
})

// Keyboard arrow navigation between invoices
function onKeydown(e: KeyboardEvent) {
  // Skip if user is typing in an input/textarea or a modal is open
  const tag = (e.target as HTMLElement)?.tagName
  if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') return
  if (editSlideoverOpen.value || refundSlideoverOpen.value || copySlideoverOpen.value) return
  if (cancelModalOpen.value || deleteModalOpen.value || issueModalOpen.value || submitModalOpen.value || paymentModalOpen.value || emailModalOpen.value || markUnpaidModalOpen.value) return

  const { prev, next } = adjacentInvoices.value
  if (e.key === 'ArrowLeft' && prev) {
    e.preventDefault()
    navigateTo(`/invoices/${prev.id}`)
  } else if (e.key === 'ArrowRight' && next) {
    e.preventDefault()
    navigateTo(`/invoices/${next.id}`)
  }
}

onMounted(() => window.addEventListener('keydown', onKeydown))
onUnmounted(() => window.removeEventListener('keydown', onKeydown))
</script>
