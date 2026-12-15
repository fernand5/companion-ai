<script setup lang="ts">
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue'

/**
 * A question before something is removed, discarded or restored. Focus lands on the safe choice, Escape takes it,
 * and focus returns to where it was. Both buttons are at least 44px.
 */
defineProps<{ question: string; confirmLabel: string; cancelLabel: string; busy?: boolean; danger?: boolean; note?: string }>()
const emit = defineEmits<{ confirm: []; cancel: [] }>()

const cancel = ref<HTMLButtonElement | null>(null)
let opener: Element | null = null

onMounted(() => {
  opener = document.activeElement
  cancel.value?.focus()
})

// After the redraw: the button that opened the question is hidden while it is asked, and shown again now.
onBeforeUnmount(() => {
  const back = opener
  void nextTick(() => {
    if (back instanceof HTMLElement && back.isConnected) back.focus()
  })
})
</script>

<template>
  <div class="space-y-2" role="group" :aria-label="question" @keydown.esc="emit('cancel')">
    <p class="text-slate-700">{{ question }}</p>
    <p v-if="note" class="text-amber-800" data-test="confirm-note">{{ note }}</p>
    <div class="flex flex-wrap gap-2">
      <button
        type="button"
        data-test="confirm"
        :disabled="busy"
        :aria-busy="busy"
        class="min-h-11 min-w-11 rounded-lg px-4 py-2 font-semibold text-white disabled:opacity-60"
        :class="danger ? 'bg-red-600 hover:bg-red-700' : 'bg-brand-600 hover:bg-brand-700'"
        @click="emit('confirm')"
      >
        {{ confirmLabel }}
      </button>
      <button ref="cancel" type="button" data-test="cancel" class="min-h-11 min-w-11 rounded-lg border border-slate-300 px-4 py-2" @click="emit('cancel')">
        {{ cancelLabel }}
      </button>
    </div>
  </div>
</template>
