<script setup>
import { getFieldCondition } from '../../utils/conditionalLogic.js'
import { getFieldWidth } from '../../utils/formLayout.js'

defineProps({
  field: { type: Object, required: true },
  editable: { type: Boolean, default: false },
  busy: { type: Boolean, default: false },
  canMoveUp: { type: Boolean, default: false },
  canMoveDown: { type: Boolean, default: false },
  typeLabel: { type: String, default: '' },
  widthLabel: { type: String, default: '100%' },
  conditionSummary: { type: String, default: '' },
})

defineEmits(['move-up', 'move-down', 'duplicate', 'edit', 'delete'])
</script>

<template>
  <li class="field-row">
    <div class="field-row-main">
      <div class="field-title-line">
        <span class="mono-badge" style="margin-right: 0.45rem;">{{ field.order }}</span>
        <strong>{{ field.label }}</strong>
        <span class="layout-badge" :title="`Largura: ${widthLabel}`">
          {{ getFieldWidth(field) === 'half' ? '50%' : (getFieldWidth(field) === 'third' ? '33%' : '100%') }}
        </span>
        <span
          v-if="getFieldCondition(field)"
          class="condition-badge"
          :title="conditionSummary"
        >
          <span aria-hidden="true">⚡</span>
          {{ conditionSummary }}
        </span>
      </div>
      <span class="field-row-meta">
        <code>{{ field.name }}</code> · {{ typeLabel || field.type }}
        <span v-if="field.is_required">· <strong>obrigatório</strong></span>
      </span>
    </div>

    <div v-if="editable" class="field-row-actions">
      <button
        class="ghost-button icon-button"
        type="button"
        :disabled="busy || !canMoveUp"
        :aria-label="`Mover campo ${field.label} para cima`"
        title="Mover para cima"
        @click="$emit('move-up')"
      >
        <span aria-hidden="true">↑</span>
      </button>
      <button
        class="ghost-button icon-button"
        type="button"
        :disabled="busy || !canMoveDown"
        :aria-label="`Mover campo ${field.label} para baixo`"
        title="Mover para baixo"
        @click="$emit('move-down')"
      >
        <span aria-hidden="true">↓</span>
      </button>
      <button
        class="ghost-button"
        type="button"
        :disabled="busy"
        :aria-label="`Duplicar campo ${field.label}`"
        title="Duplicar este campo"
        @click="$emit('duplicate')"
      >
        Duplicar
      </button>
      <button
        class="ghost-button"
        type="button"
        :disabled="busy"
        :aria-label="`Editar campo ${field.label}`"
        @click="$emit('edit')"
      >
        Editar
      </button>
      <button
        class="ghost-button ghost-danger"
        type="button"
        :disabled="busy"
        :aria-label="`Remover campo ${field.label}`"
        @click="$emit('delete')"
      >
        Remover
      </button>
    </div>
  </li>
</template>
