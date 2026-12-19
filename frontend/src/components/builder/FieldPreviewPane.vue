<script setup>
import FormResponseField from '../FormResponseField.vue'
import StatusBadge from '../StatusBadge.vue'
import { getFieldWidthClass } from '../../utils/formLayout.js'

defineProps({
  layoutMode: { type: String, default: 'cards' },
  previewFields: { type: Array, default: () => [] },
  groupedSections: { type: Array, default: () => [] },
  currentSection: { type: Object, default: null },
  stepIndex: { type: Number, default: 0 },
  totalSteps: { type: Number, default: 0 },
  previewValues: { type: Object, required: true },
})

defineEmits(['update:step-index'])
</script>

<template>
  <section class="preview-surface" aria-labelledby="live-preview-heading">
    <div class="card-heading">
      <h2 id="live-preview-heading">Pré-visualização do preenchimento</h2>
      <StatusBadge tone="muted" :label="layoutMode === 'wizard' ? 'Modo Etapas (Wizard)' : 'Modo Cards Contínuos'" />
    </div>
    <p class="panel-subtitle" style="margin-bottom: 1.15rem;">
      Veja em tempo real como esta ficha será apresentada com o layout em colunas configurado.
    </p>

    <div v-if="!previewFields.length" class="empty-state">
      <p>Adicione campos ou comece a digitar um rótulo para visualizar a ficha aqui.</p>
    </div>

    <div v-else class="preview-layout-container">
      <nav v-if="layoutMode === 'wizard' && totalSteps > 1" class="wizard-stepper" aria-label="Etapas da simulação">
        <button
          v-for="(sec, idx) in groupedSections"
          :key="sec.id"
          type="button"
          class="wizard-step-pill"
          :class="{ active: stepIndex === idx }"
          @click="$emit('update:step-index', idx)"
        >
          <span class="wizard-step-number" aria-hidden="true">{{ idx + 1 }}</span>
          <span>{{ sec.title }}</span>
        </button>
      </nav>

      <template v-if="layoutMode === 'wizard' && totalSteps > 1">
        <section v-if="currentSection" class="form-section-card">
          <div class="section-card-header">
            <div>
              <h3 class="section-card-title">{{ currentSection.title }}</h3>
              <p v-if="currentSection.description" class="section-card-desc">
                {{ currentSection.description }}
              </p>
            </div>
            <span class="mono-badge">Etapa {{ stepIndex + 1 }} de {{ totalSteps }}</span>
          </div>

          <div class="form-grid">
            <div
              v-for="field in currentSection.fields"
              :key="`preview-${field.id}`"
              :class="getFieldWidthClass(field)"
            >
              <FormResponseField
                v-model="previewValues[field.name]"
                :field="field"
                id-prefix="preview"
              />
            </div>
          </div>
        </section>
      </template>

      <template v-else>
        <section
          v-for="sec in groupedSections"
          :key="sec.id"
          class="form-section-card"
        >
          <div v-if="!sec.isDefault || groupedSections.length > 1" class="section-card-header">
            <div>
              <h3 class="section-card-title">{{ sec.title }}</h3>
              <p v-if="sec.description" class="section-card-desc">{{ sec.description }}</p>
            </div>
            <span class="mono-badge">{{ sec.fields.length }} campo(s)</span>
          </div>

          <div class="form-grid">
            <div
              v-for="field in sec.fields"
              :key="`preview-${field.id}`"
              :class="getFieldWidthClass(field)"
            >
              <FormResponseField
                v-model="previewValues[field.name]"
                :field="field"
                id-prefix="preview"
              />
            </div>
          </div>
        </section>
      </template>
    </div>
  </section>
</template>
