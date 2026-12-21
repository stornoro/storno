<script setup lang="ts">
const props = defineProps<{
  open: boolean
}>()

const emit = defineEmits<{
  'update:open': [value: boolean]
  'enabled': [backupCodes: string[]]
}>()

const { t: $t } = useI18n()
const mfa = useMfa()
const toast = useToast()

const steps = ['qr', 'verify', 'backup'] as const
const step = ref<(typeof steps)[number]>('qr')
const stepIndex = computed(() => steps.indexOf(step.value))
const loading = ref(false)
const qrCode = ref('')
const secret = ref('')
const code = ref('')
const backupCodes = ref<string[]>([])

watch(() => props.open, async (isOpen) => {
  if (isOpen) {
    step.value = 'qr'
    code.value = ''
    backupCodes.value = []
    loading.value = true
    try {
      const result = await mfa.setupTotp()
      qrCode.value = result.qrCode
      secret.value = result.secret
    }
    catch {
      toast.add({ title: $t('settings.mfa.enableError'), color: 'error' })
      emit('update:open', false)
    }
    finally {
      loading.value = false
    }
  }
})

async function onVerify() {
  if (code.value.length !== 6) return
  loading.value = true
  try {
    const result = await mfa.enableTotp(code.value)
    backupCodes.value = result.backupCodes
    step.value = 'backup'
    toast.add({ title: $t('settings.mfa.enableSuccess'), color: 'success' })
  }
  catch {
    toast.add({ title: $t('settings.mfa.invalidCode'), color: 'error' })
  }
  finally {
    loading.value = false
  }
}

function onClose() {
  if (step.value === 'backup') {
    emit('enabled', backupCodes.value)
  }
  emit('update:open', false)
}

function formatSecret(s: string): string {
  return s.match(/.{1,4}/g)?.join(' ') ?? s
}
</script>

<template>
  <UModal :open="open" :ui="{ footer: 'bg-muted/60' }" @update:open="onClose">
    <template #header>
      <div class="flex min-w-0 items-center gap-3">
        <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary">
          <UIcon name="i-lucide-shield-check" class="size-5" />
        </span>
        <div class="min-w-0">
          <h3 class="truncate font-semibold text-highlighted">{{ $t('settings.mfa.setupTitle') }}</h3>
          <p class="text-sm text-muted">{{ $t('settings.mfa.stepOf', { current: stepIndex + 1, total: steps.length }) }}</p>
        </div>
      </div>
    </template>

    <template #body>
      <div class="space-y-5">
        <div class="flex gap-1.5" role="progressbar" :aria-valuenow="stepIndex + 1" aria-valuemin="1" :aria-valuemax="steps.length">
          <span
            v-for="(s, i) in steps"
            :key="s"
            class="h-1 flex-1 rounded-full"
            :class="i <= stepIndex ? 'bg-primary' : 'bg-elevated'"
          />
        </div>

        <!-- Step 1: QR Code -->
        <template v-if="step === 'qr'">
          <p class="text-sm text-muted">{{ $t('settings.mfa.setupStep1') }}</p>

          <div v-if="loading" class="flex justify-center py-8">
            <UIcon name="i-lucide-loader-2" class="size-8 animate-spin text-muted" />
          </div>
          <div v-else class="flex flex-col items-center gap-4">
            <img :src="qrCode" alt="QR Code" class="w-64 h-64 rounded-lg border border-default" />

            <div class="w-full">
              <p class="text-sm text-muted mb-1">{{ $t('settings.mfa.setupStep2') }}</p>
              <div class="bg-elevated rounded-lg px-3 py-2 font-mono text-sm text-center select-all break-all">
                {{ formatSecret(secret) }}
              </div>
            </div>
          </div>
        </template>

        <!-- Step 2: Verify Code -->
        <template v-if="step === 'verify'">
          <p class="text-sm text-muted">{{ $t('settings.mfa.setupStep3') }}</p>

          <UFormField :label="$t('settings.mfa.verifyCode')">
            <UInput
              v-model="code"
              :placeholder="$t('auth.mfaTotpPlaceholder')"
              maxlength="6"
              inputmode="numeric"
              pattern="[0-9]*"
              autofocus
              class="w-full font-mono text-center text-lg tracking-widest"
              @keydown.enter="onVerify"
            />
          </UFormField>
        </template>

        <!-- Step 3: Backup Codes -->
        <template v-if="step === 'backup'">
          <SettingsBackupCodesDisplay :codes="backupCodes" />
        </template>
      </div>
    </template>

    <template #footer>
      <div class="flex w-full items-center justify-between gap-2">
        <UButton v-if="step === 'verify'" variant="ghost" color="neutral" @click="step = 'qr'">
          {{ $t('common.back') }}
        </UButton>
        <span v-else />
        <UButton v-if="step === 'qr'" :disabled="loading" @click="step = 'verify'">
          {{ $t('common.next') }}
        </UButton>
        <UButton v-else-if="step === 'verify'" :loading="loading" :disabled="code.length !== 6" @click="onVerify">
          {{ $t('settings.mfa.verifyButton') }}
        </UButton>
        <UButton v-else @click="onClose">
          {{ $t('common.close') }}
        </UButton>
      </div>
    </template>
  </UModal>
</template>
