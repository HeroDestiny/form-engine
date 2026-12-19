<script setup>
defineProps({
  draft: { type: Object, required: true },
  isEditing: { type: Boolean, default: false },
  saving: { type: Boolean, default: false },
  needsOptions: { type: Boolean, default: false },
  isFileField: { type: Boolean, default: false },
  existingSections: { type: Array, default: () => [] },
  fieldTypes: { type: Array, default: () => [] },
  availableConditionTargets: { type: Array, default: () => [] },
  conditionOperators: { type: Array, default: () => [] },
  targetFieldChoices: { type: Array, default: () => [] },
})

defineEmits(['submit', 'cancel-edit'])
</script>

<template>
  <div class="form-card">
    <h2>{{ isEditing ? 'Editar campo' : 'Novo campo' }}</h2>
    <p class="panel-subtitle" style="margin-bottom: 1rem;">
      Configure rótulo, identificador técnico, grupo lógico e layout em colunas.
    </p>

    <form class="form" @submit.prevent="$emit('submit')">
      <fieldset class="response-fields form">
        <div class="field">
          <label for="builder-field-label">
            <span>Rótulo visível</span>
            <span class="required-indicator" aria-hidden="true">*</span>
          </label>
          <input
            id="builder-field-label"
            v-model="draft.label"
            type="text"
            required
            minlength="2"
            maxlength="255"
            placeholder="Ex.: Número do Benefício"
          />
        </div>

        <div class="field">
          <label for="builder-field-name">
            <span>Nome técnico</span>
            <span class="required-indicator" aria-hidden="true">*</span>
          </label>
          <input
            id="builder-field-name"
            v-model="draft.name"
            type="text"
            required
            pattern="^[a-z0-9_]+$"
            maxlength="100"
            placeholder="ex.: numero_beneficio"
            aria-describedby="builder-field-name-hint"
          />
          <small id="builder-field-name-hint" class="field-hint">
            Use apenas letras minúsculas sem acento, números e sublinhado (<code>_</code>).
          </small>
        </div>

        <div class="field">
          <label for="builder-field-section">
            <span>Grupo / Card Lógico (opcional)</span>
          </label>
          <input
            id="builder-field-section"
            v-model="draft.section"
            type="text"
            list="builder-section-suggestions"
            maxlength="100"
            placeholder="ex.: Identificação Básica, Endereço..."
            aria-describedby="builder-field-section-hint"
          />
          <datalist id="builder-section-suggestions">
            <option v-for="s in existingSections" :key="s" :value="s" />
          </datalist>
          <small id="builder-field-section-hint" class="field-hint">
            Campos com o mesmo grupo são reunidos visualmente no mesmo card.
          </small>
        </div>

        <div v-if="draft.section" class="field">
          <label for="builder-field-section-desc">
            <span>Subtítulo do Grupo (opcional)</span>
          </label>
          <input
            id="builder-field-section-desc"
            v-model="draft.section_description"
            type="text"
            maxlength="255"
            placeholder="ex.: Preencha seus dados de localização e residência"
          />
        </div>

        <div class="field">
          <label for="builder-field-width">Largura no formulário (colunas)</label>
          <select id="builder-field-width" v-model="draft.width">
            <option value="full">Largura total (100% — 12 colunas)</option>
            <option value="half">Metade da linha (50% — 6 colunas)</option>
            <option value="third">Um terço da linha (33% — 4 colunas)</option>
          </select>
        </div>

        <div class="field">
          <label for="builder-field-type">Tipo de resposta</label>
          <select id="builder-field-type" v-model="draft.type">
            <option v-for="t in fieldTypes" :key="t.value" :value="t.value">
              {{ t.label }}
            </option>
          </select>
        </div>

        <div class="field">
          <label for="builder-field-order">
            <span>Ordem de exibição</span>
            <span class="required-indicator" aria-hidden="true">*</span>
          </label>
          <input
            id="builder-field-order"
            v-model.number="draft.order"
            type="number"
            min="1"
            max="2147483647"
            step="1"
            required
          />
        </div>

        <label for="builder-field-required" class="field field-inline">
          <input id="builder-field-required" v-model="draft.is_required" type="checkbox" />
          <span>Preenchimento obrigatório</span>
        </label>

        <div v-if="needsOptions" class="field">
          <label for="builder-field-options">
            <span>Opções de escolha</span>
            <span class="required-indicator" aria-hidden="true">*</span>
          </label>
          <textarea
            id="builder-field-options"
            v-model="draft.optionsText"
            rows="4"
            placeholder="sim|Sim&#10;nao|Não"
            aria-describedby="builder-field-options-hint"
          />
          <small id="builder-field-options-hint" class="field-hint">
            Informe uma opção por linha, usando <code>valor|Rótulo</code> ou apenas o texto.
          </small>
        </div>

        <div v-if="isFileField" class="field">
          <label for="builder-field-file-options">
            <span>Formatos permitidos (opcional)</span>
          </label>
          <textarea
            id="builder-field-file-options"
            v-model="draft.optionsText"
            rows="3"
            placeholder="pdf|Documento PDF&#10;png|Imagem PNG&#10;jpg|Imagem JPG"
            aria-describedby="builder-field-file-options-hint"
          />
          <small id="builder-field-file-options-hint" class="field-hint">
            Informe as extensões permitidas, uma por linha (ex: <code>pdf|PDF</code> ou apenas <code>pdf</code>). Se vazio, aceita PDF, imagens e documentos padrão.
          </small>
        </div>

        <div class="conditional-section-box">
          <label for="builder-field-is-conditional" class="field field-inline" style="margin-bottom: 0.5rem;">
            <input
              id="builder-field-is-conditional"
              v-model="draft.is_conditional"
              type="checkbox"
              :disabled="!availableConditionTargets.length"
            />
            <span><strong>Regra de exibição condicional</strong></span>
          </label>

          <small v-if="!availableConditionTargets.length" class="field-hint">
            Cadastre pelo menos outro campo nesta versão para habilitar condições de exibição.
          </small>

          <div v-else-if="draft.is_conditional" class="conditional-rules-grid">
            <div class="field">
              <label for="builder-condition-field">Quando o campo</label>
              <select id="builder-condition-field" v-model="draft.condition_field" required>
                <option value="" disabled>Selecione um campo de disparo…</option>
                <option v-for="target in availableConditionTargets" :key="target.id" :value="target.name">
                  {{ target.label }} ({{ target.name }})
                </option>
              </select>
            </div>

            <div class="field">
              <label for="builder-condition-operator">Condição</label>
              <select id="builder-condition-operator" v-model="draft.condition_operator">
                <option v-for="op in conditionOperators" :key="op.value" :value="op.value">
                  {{ op.label }}
                </option>
              </select>
            </div>

            <div v-if="!['filled', 'empty'].includes(draft.condition_operator)" class="field">
              <label for="builder-condition-value">Valor esperado</label>
              <select
                v-if="targetFieldChoices.length"
                id="builder-condition-value"
                v-model="draft.condition_value"
              >
                <option value="">Selecione a opção esperada…</option>
                <option v-for="choice in targetFieldChoices" :key="choice.value" :value="choice.value">
                  {{ choice.label }} ({{ choice.value }})
                </option>
              </select>
              <input
                v-else
                id="builder-condition-value"
                v-model="draft.condition_value"
                type="text"
                placeholder="ex.: sim, 10, outros"
              />
            </div>
          </div>
        </div>

        <div class="form-actions-inline">
          <button class="primary-button" type="submit" :disabled="saving">
            {{ saving ? 'Salvando…' : (isEditing ? 'Salvar alterações' : 'Adicionar campo') }}
          </button>
          <button v-if="isEditing" class="ghost-button" type="button" @click="$emit('cancel-edit')">
            Cancelar edição
          </button>
        </div>
      </fieldset>
    </form>
  </div>
</template>
