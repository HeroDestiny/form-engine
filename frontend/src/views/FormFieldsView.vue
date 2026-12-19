<script setup>
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { getForm, listFormVersions, listFields, createField, updateField, deleteField } from '../api'
import { canManageForms } from '../auth/session.js'
import { fieldPayload, nextFieldOrder, previewFieldFromDraft, reorderFieldPair, sortedFields } from '../utils/formValues.js'
import { FIELD_PRESETS, BLOCK_PRESETS, generateUniqueFieldName, duplicateFieldDraft } from '../utils/formPresets.js'
import { getFieldCondition, getFieldChoices, filterVisibleFields } from '../utils/conditionalLogic.js'
import {
  extractUniqueSections,
  getFieldSection,
  getFieldSectionDescription,
  getFieldWidth,
  getFormLayoutMode,
  groupFieldsBySection,
} from '../utils/formLayout.js'
import {
  applyFieldOrders,
  fieldFromResponse,
  removeFieldById,
  upsertField,
} from '../utils/fieldCollection.js'
import { errorMessage } from '../composables/useListing.js'
import { usePageBreadcrumbs } from '../composables/useBreadcrumbs.js'
import { pushToast } from '../composables/useToast.js'
import StatusBadge from '../components/StatusBadge.vue'
import ConfirmDialog from '../components/ConfirmDialog.vue'
import FieldListItem from '../components/builder/FieldListItem.vue'
import FieldEditorForm from '../components/builder/FieldEditorForm.vue'
import FieldPreviewPane from '../components/builder/FieldPreviewPane.vue'
import PresetsDrawer from '../components/builder/PresetsDrawer.vue'

const route = useRoute()
const formId = route.params.formId
const versionId = route.params.versionId
const { setBreadcrumbs } = usePageBreadcrumbs()

const state = reactive({
  loading: false,
  loaded: false,
  error: '',
  message: '',
  form: null,
  version: null,
  fields: [],
  saving: false,
  deleting: false,
  editingId: null,
  deletingField: null,
})

// Escritas em andamento: o editor nunca é bloqueado nem recarregado;
// só os itens afetados ficam momentaneamente indisponíveis.
const busyIds = reactive(new Set())
const pendingOps = ref(0)
const lastSavedAt = ref(null)
const syncFailed = ref(false)

const syncStatus = computed(() => {
  if (pendingOps.value > 0) return { tone: 'saving', text: 'Salvando…' }
  if (syncFailed.value) return { tone: 'error', text: 'Falha ao salvar a última alteração' }
  if (lastSavedAt.value) return { tone: 'saved', text: 'Todas as alterações salvas' }
  return { tone: 'idle', text: '' }
})

async function trackWrite(fn, busyKeys = []) {
  pendingOps.value += 1
  syncFailed.value = false
  busyKeys.forEach(key => busyIds.add(key))
  try {
    const result = await fn()
    lastSavedAt.value = Date.now()
    return result
  } catch (error) {
    syncFailed.value = true
    throw error
  } finally {
    busyKeys.forEach(key => busyIds.delete(key))
    pendingOps.value -= 1
  }
}

const viewMode = ref('split')
const previewValues = reactive({})
const drawerOpen = ref(false)
const presetFilterTab = ref('all')
const presetSearch = ref('')
const insertingBlock = ref(false)
const versionLayoutMode = ref('cards')
const previewStepIndex = ref(0)

const newField = reactive({
  label: '',
  name: '',
  type: 'text',
  is_required: true,
  order: 1,
  optionsText: '',
  is_conditional: false,
  condition_field: '',
  condition_operator: 'equals',
  condition_value: '',
  section: '',
  section_description: '',
  width: 'full',
})

const fieldTypes = [
  { value: 'text', label: 'Texto curto' },
  { value: 'textarea', label: 'Texto longo' },
  { value: 'number', label: 'Número' },
  { value: 'email', label: 'E-mail' },
  { value: 'date', label: 'Data' },
  { value: 'select', label: 'Lista de seleção' },
  { value: 'radio', label: 'Opção única (rádio)' },
  { value: 'checkbox', label: 'Múltipla escolha (caixas)' },
  { value: 'file', label: 'Arquivo / Anexo' },
]
const typeLabels = Object.fromEntries(fieldTypes.map(item => [item.value, item.label]))

const conditionOperators = [
  { value: 'equals', label: 'É igual a' },
  { value: 'not_equals', label: 'É diferente de' },
  { value: 'in', label: 'Está contido em (múltipla escolha)' },
  { value: 'filled', label: 'Está preenchido / não vazio' },
  { value: 'empty', label: 'Está vazio / em branco' },
]

const widthLabels = {
  full: '100% (Largura total)',
  half: '50% (Metade)',
  third: '33% (1/3)',
}

const needsOptions = computed(() => ['select', 'radio', 'checkbox'].includes(newField.type))
const isFileField = computed(() => newField.type === 'file')
const isEditing = computed(() => state.editingId !== null)
const editable = computed(() => state.loaded && state.version && !state.version.is_published && canManageForms.value)

const existingSections = computed(() => extractUniqueSections(state.fields))
const groupedBuilderSections = computed(() => groupFieldsBySection(state.fields))

watch(() => state.fields, (fields) => {
  versionLayoutMode.value = getFormLayoutMode(fields)
}, { immediate: true })

const availableConditionTargets = computed(() => {
  return state.fields.filter(f => f.id !== state.editingId && f.name !== newField.name)
})

const selectedTargetField = computed(() => {
  return availableConditionTargets.value.find(f => f.name === newField.condition_field) || null
})

const targetFieldChoices = computed(() => {
  if (!selectedTargetField.value) return []
  return getFieldChoices(selectedTargetField.value)
})

const previewFields = computed(() => {
  const base = state.fields.filter(item => item.id !== state.editingId)
  const condition = newField.is_conditional && newField.condition_field
    ? {
        field: newField.condition_field,
        operator: newField.condition_operator,
        value: newField.condition_value,
      }
    : null
  const draft = editable.value ? previewFieldFromDraft({
    ...newField,
    condition,
    layout_mode: versionLayoutMode.value,
    id: state.editingId || 'draft-preview',
  }) : null
  const all = sortedFields(draft ? [...base, draft] : state.fields)
  return filterVisibleFields(all, previewValues)
})

const groupedPreviewSections = computed(() => groupFieldsBySection(previewFields.value))
const totalPreviewSteps = computed(() => groupedPreviewSections.value.length)
const currentPreviewSection = computed(() => groupedPreviewSections.value[previewStepIndex.value] || null)

watch(totalPreviewSteps, count => {
  if (previewStepIndex.value >= count) {
    previewStepIndex.value = Math.max(0, count - 1)
  }
})

const filteredFieldPresets = computed(() => {
  const query = presetSearch.value.trim().toLowerCase()
  if (!query) return FIELD_PRESETS
  return FIELD_PRESETS.filter(p =>
    p.label.toLowerCase().includes(query) ||
    p.name.toLowerCase().includes(query) ||
    p.description.toLowerCase().includes(query) ||
    p.badge.toLowerCase().includes(query),
  )
})

const filteredBlockPresets = computed(() => {
  const query = presetSearch.value.trim().toLowerCase()
  if (!query) return BLOCK_PRESETS
  return BLOCK_PRESETS.filter(b =>
    b.name.toLowerCase().includes(query) ||
    b.description.toLowerCase().includes(query) ||
    b.badge.toLowerCase().includes(query),
  )
})

function formatConditionSummary(cond) {
  if (!cond || !cond.field) return ''
  const opMap = {
    equals: 'igual a',
    not_equals: 'diferente de',
    in: 'contido em',
    filled: 'preenchido',
    empty: 'em branco',
  }
  const opLabel = opMap[cond.operator] || cond.operator
  if (['filled', 'empty'].includes(cond.operator)) {
    return `Se “${cond.field}” estiver ${opLabel}`
  }
  return `Se “${cond.field}” for ${opLabel} “${cond.value ?? ''}”`
}

function syncPreviewDefaults(fields) {
  for (const field of fields) {
    if (field.type === 'checkbox' && !Array.isArray(previewValues[field.name])) {
      previewValues[field.name] = []
    } else if (field.type === 'file') {
      previewValues[field.name] = previewValues[field.name] ?? null
    } else if (field.type !== 'checkbox' && Array.isArray(previewValues[field.name])) {
      previewValues[field.name] = ''
    } else if (!(field.name in previewValues)) {
      previewValues[field.name] = field.type === 'checkbox' ? [] : (field.type === 'file' ? null : '')
    }
  }
}

async function loadData() {
  state.loading = true
  state.loaded = false
  state.error = ''
  try {
    const [form, versions, fields] = await Promise.all([
      getForm(formId),
      listFormVersions(formId),
      listFields(formId, versionId),
    ])
    const version = versions?.data?.versions?.find(item => String(item.id) === String(versionId))
    if (!version) throw new Error('Versão não encontrada neste formulário.')
    state.form = form.data.form
    state.version = version
    state.fields = sortedFields(fields?.data?.fields ?? [])
    syncPreviewDefaults(state.fields)
    setBreadcrumbs([
      { label: 'Formulários', to: '/' },
      { label: state.form?.name || `Formulário #${formId}`, to: `/forms/${formId}` },
      { label: `Versão ${version.version_number} · Campos` },
    ])
    state.loaded = true
  } catch (error) {
    state.error = error.body ? errorMessage(error) : error.message
  } finally {
    state.loading = false
  }
}

/** Recarrega somente os campos, em silêncio (sem esqueleto e sem desmontar o editor). */
async function refreshFields() {
  try {
    const fields = await listFields(formId, versionId)
    state.fields = sortedFields(fields?.data?.fields ?? [])
    syncPreviewDefaults(state.fields)
  } catch (error) {
    state.error = error.body ? errorMessage(error) : error.message
  }
}

function applyServerField(response) {
  const saved = fieldFromResponse(response)
  if (!saved) return false
  state.fields = upsertField(state.fields, saved)
  syncPreviewDefaults(state.fields)
  return true
}

function focusLabelInput() {
  nextTick(() => document.getElementById('builder-field-label')?.focus({ preventScroll: true }))
}

function cancelEdit() {
  state.editingId = null
  Object.assign(newField, {
    label: '',
    name: '',
    type: 'text',
    is_required: true,
    order: nextFieldOrder(state.fields),
    optionsText: '',
    is_conditional: false,
    condition_field: '',
    condition_operator: 'equals',
    condition_value: '',
    section: '',
    section_description: '',
    width: 'full',
  })
}

function startEditField(field) {
  if (!editable.value) return
  state.editingId = field.id
  const cond = getFieldCondition(field)
  const choices = getFieldChoices(field)
  const sec = getFieldSection(field)
  const secDesc = getFieldSectionDescription(field)
  const w = getFieldWidth(field)
  Object.assign(newField, {
    label: field.label,
    name: field.name,
    type: field.type,
    is_required: field.is_required,
    order: field.order,
    optionsText: (choices || []).map(option => `${option.value}|${option.label}`).join('\n'),
    is_conditional: Boolean(cond && cond.field),
    condition_field: cond?.field || '',
    condition_operator: cond?.operator || 'equals',
    condition_value: cond?.value ?? '',
    section: sec || '',
    section_description: secDesc || '',
    width: w || 'full',
  })
  if (viewMode.value === 'preview') viewMode.value = 'split'
  state.error = ''
  state.message = ''
}

function fieldToApiPayload(field, nextOrder) {
  const payload = {
    label: field.label,
    name: field.name,
    type: field.type,
    is_required: !!field.is_required,
    order: nextOrder,
    layout_mode: versionLayoutMode.value,
  }
  const choices = getFieldChoices(field)
  const cond = getFieldCondition(field)
  const sec = getFieldSection(field)
  const secDesc = getFieldSectionDescription(field)
  const w = getFieldWidth(field)

  if (choices && choices.length) {
    payload.options = choices
  }
  if (cond && cond.field) {
    payload.condition = cond
  }
  if (sec) {
    payload.section = sec
  }
  if (secDesc) {
    payload.section_description = secDesc
  }
  if (w && w !== 'full') {
    payload.width = w
  }
  return payload
}

async function moveField(index, direction) {
  if (!editable.value) return
  const pair = reorderFieldPair(state.fields, index, direction)
  if (!pair) return
  const { current, target, currentNextOrder, targetNextOrder } = pair
  if (busyIds.has(current.id) || busyIds.has(target.id)) return

  // Atualização otimista: a lista já muda na tela; a API confirma em segundo plano.
  const snapshot = state.fields
  state.fields = applyFieldOrders(state.fields, {
    [current.id]: currentNextOrder,
    [target.id]: targetNextOrder,
  })
  state.error = ''

  try {
    const [first, second] = await trackWrite(() => Promise.all([
      updateField(formId, versionId, current.id, fieldToApiPayload(current, currentNextOrder)),
      updateField(formId, versionId, target.id, fieldToApiPayload(target, targetNextOrder)),
    ]), [current.id, target.id])
    applyServerField(first)
    applyServerField(second)
    if (!isEditing.value) newField.order = nextFieldOrder(state.fields)
    pushToast(`Campo “${current.label}” movido para a posição ${currentNextOrder}.`)
  } catch (error) {
    state.fields = snapshot
    state.error = error.body ? errorMessage(error) : error.message
    await refreshFields()
  }
}

async function handleCreateField() {
  if (!editable.value || state.saving) return
  state.saving = true
  state.error = ''
  state.message = ''
  try {
    const condition = newField.is_conditional && newField.condition_field
      ? {
          field: newField.condition_field,
          operator: newField.condition_operator,
          value: newField.condition_value,
        }
      : null

    const payload = fieldPayload({
      ...newField,
      condition,
      layout_mode: versionLayoutMode.value,
    })

    const wasEditing = isEditing.value
    const editingId = state.editingId
    const response = await trackWrite(() => (wasEditing
      ? updateField(formId, versionId, editingId, payload)
      : createField(formId, versionId, payload)))

    if (!applyServerField(response)) await refreshFields()
    cancelEdit()
    focusLabelInput()
    state.message = 'Campo salvo com sucesso.'
    pushToast(state.message)
  } catch (error) {
    state.error = error.body ? errorMessage(error) : error.message
  } finally {
    state.saving = false
  }
}

async function handleDuplicateField(field) {
  if (!editable.value || busyIds.has(field.id)) return
  state.error = ''
  state.message = ''
  try {
    const draft = duplicateFieldDraft(field, state.fields)
    const choices = getFieldChoices(field)
    const cond = getFieldCondition(field)
    const payload = {
      label: draft.label,
      name: draft.name,
      type: draft.type,
      is_required: draft.is_required,
      order: draft.order,
      section: draft.section,
      section_description: draft.section_description,
      width: draft.width,
      layout_mode: versionLayoutMode.value,
    }
    if (choices && choices.length) {
      payload.options = choices
    }
    if (cond && cond.field) {
      payload.condition = cond
    }
    const response = await trackWrite(() => createField(formId, versionId, payload), [field.id])
    if (!applyServerField(response)) await refreshFields()
    if (!isEditing.value) newField.order = nextFieldOrder(state.fields)
    state.message = `Campo duplicado com sucesso como “${draft.label}”.`
    pushToast(state.message)
  } catch (error) {
    state.error = error.body ? errorMessage(error) : error.message
  }
}

async function setVersionLayoutMode(mode) {
  if (!editable.value || versionLayoutMode.value === mode) return
  const previousMode = versionLayoutMode.value
  versionLayoutMode.value = mode
  previewStepIndex.value = 0
  if (state.fields.length > 0) {
    const firstField = state.fields[0]
    if (busyIds.has(firstField.id)) {
      versionLayoutMode.value = previousMode
      return
    }
    try {
      const payload = fieldToApiPayload(firstField, firstField.order)
      payload.layout_mode = mode
      const response = await trackWrite(() => updateField(formId, versionId, firstField.id, payload), [firstField.id])
      if (!applyServerField(response)) await refreshFields()
      pushToast(`Modo alterado para ${mode === 'wizard' ? 'Etapas (Wizard)' : 'Cards Contínuos'}.`)
    } catch (err) {
      versionLayoutMode.value = previousMode
      state.error = err.body ? errorMessage(err) : err.message
    }
  }
}

function openPresetsDrawer() {
  presetSearch.value = ''
  drawerOpen.value = true
}

function closePresetsDrawer() {
  drawerOpen.value = false
}

function applyPresetToEditor(preset) {
  const uniqueName = generateUniqueFieldName(preset.name, state.fields)
  const choices = Array.isArray(preset.options) ? preset.options : []
  Object.assign(newField, {
    label: preset.label,
    name: uniqueName,
    type: preset.type,
    is_required: preset.is_required,
    order: nextFieldOrder(state.fields),
    optionsText: choices.map(opt => `${opt.value}|${opt.label}`).join('\n'),
    is_conditional: false,
    condition_field: '',
    condition_operator: 'equals',
    condition_value: '',
    section: preset.section || '',
    section_description: preset.section_description || '',
    width: preset.width || 'full',
  })
  closePresetsDrawer()
  pushToast(`Preset “${preset.label}” carregado no editor.`)
}

async function insertPresetDirectly(preset) {
  const busyKey = `preset:${preset.id}`
  if (!editable.value || busyIds.has(busyKey)) return
  state.error = ''
  state.message = ''
  try {
    const uniqueName = generateUniqueFieldName(preset.name, state.fields)
    const choices = Array.isArray(preset.options) ? preset.options : []
    const payload = {
      label: preset.label,
      name: uniqueName,
      type: preset.type,
      is_required: preset.is_required,
      order: nextFieldOrder(state.fields),
      section: preset.section || null,
      section_description: preset.section_description || null,
      width: preset.width || 'full',
      layout_mode: versionLayoutMode.value,
    }
    if (choices.length) {
      payload.options = choices
    }
    const response = await trackWrite(() => createField(formId, versionId, payload), [busyKey])
    if (!applyServerField(response)) await refreshFields()
    if (!isEditing.value) newField.order = nextFieldOrder(state.fields)
    closePresetsDrawer()
    state.message = `Campo “${preset.label}” adicionado à versão.`
    pushToast(state.message)
  } catch (error) {
    state.error = error.body ? errorMessage(error) : error.message
  }
}

async function insertBlockDirectly(block) {
  if (!editable.value || insertingBlock.value) return
  insertingBlock.value = true
  state.error = ''
  state.message = ''
  try {
    await trackWrite(async () => {
      let currentOrder = nextFieldOrder(state.fields)
      const existing = [...state.fields]

      for (const fieldTemplate of block.fields) {
        const uniqueName = generateUniqueFieldName(fieldTemplate.name, existing)
        const choices = Array.isArray(fieldTemplate.options) ? fieldTemplate.options : []
        const payload = {
          label: fieldTemplate.label,
          name: uniqueName,
          type: fieldTemplate.type,
          is_required: fieldTemplate.is_required,
          order: currentOrder++,
          section: fieldTemplate.section || block.name,
          section_description: fieldTemplate.section_description || null,
          width: fieldTemplate.width || 'full',
          layout_mode: versionLayoutMode.value,
        }
        if (choices.length) {
          payload.options = choices
        }
        const created = await createField(formId, versionId, payload)
        // Cada campo aparece na tela assim que é criado.
        if (!applyServerField(created)) await refreshFields()
        existing.push(fieldFromResponse(created) ?? { name: uniqueName, order: payload.order })
      }
    })

    if (!isEditing.value) newField.order = nextFieldOrder(state.fields)
    closePresetsDrawer()
    state.message = `Bloco “${block.name}” (${block.fields.length} campos) adicionado com sucesso.`
    pushToast(state.message)
  } catch (error) {
    state.error = error.body ? errorMessage(error) : error.message
  } finally {
    insertingBlock.value = false
  }
}

async function confirmDeleteField() {
  const field = state.deletingField
  if (!field || !editable.value || state.deleting) return
  state.deleting = true
  state.error = ''
  state.message = ''
  try {
    await trackWrite(() => deleteField(formId, versionId, field.id), [field.id])
    state.fields = removeFieldById(state.fields, field.id)
    if (state.editingId === field.id) cancelEdit()
    else if (!isEditing.value) newField.order = nextFieldOrder(state.fields)
    state.deletingField = null
    state.message = `Campo “${field.label}” removido.`
    pushToast(state.message)
  } catch (error) {
    state.error = error.body ? errorMessage(error) : error.message
    state.deletingField = null
    await refreshFields()
  } finally {
    state.deleting = false
  }
}

onMounted(async () => {
  await loadData()
  cancelEdit()
})
</script>

<template>
  <div class="page-stack" :aria-busy="state.loading">
    <template v-if="state.loading">
      <span class="sr-only" role="status">Carregando campos…</span>
      <div class="surface-card skeleton-list" aria-hidden="true">
        <div class="skeleton-block w-50" style="height: 1.75rem;" />
        <div class="skeleton-block w-35" />
        <div v-for="n in 3" :key="n" class="skeleton-row">
          <div class="skeleton-lines">
            <div class="skeleton-block w-50" />
            <div class="skeleton-block w-80" />
          </div>
          <div class="skeleton-block btn" />
        </div>
      </div>
    </template>

    <template v-else-if="state.loaded">
      <div class="page-header">
        <div>
          <div class="card-heading" style="margin-bottom: 0.35rem;">
            <h1>{{ state.form?.name || 'Formulário' }}</h1>
            <StatusBadge
              :tone="state.version?.is_published ? 'success' : 'warning'"
              :label="state.version?.is_published ? `Versão ${state.version.version_number} publicada` : `Versão ${state.version?.version_number || versionId} em edição`"
            />
          </div>
          <p class="panel-subtitle">
            {{ state.fields.length }} campo(s) configurado(s) em {{ groupedBuilderSections.length }} grupo(s) lógico(s)
          </p>
          <p class="builder-sync-status" :class="`is-${syncStatus.tone}`" role="status" aria-live="polite">
            {{ syncStatus.text }}
          </p>
        </div>

        <div class="builder-toolbar">
          <!-- Seletor de Modo de Apresentação no Preenchimento -->
          <div v-if="editable" class="view-switcher" role="group" aria-label="Modo de apresentação aos respondentes">
            <button
              type="button"
              :aria-pressed="versionLayoutMode === 'cards'"
              title="Exibir como cards contínuos em página única"
              @click="setVersionLayoutMode('cards')"
            >
              📄 Cards
            </button>
            <button
              type="button"
              :aria-pressed="versionLayoutMode === 'wizard'"
              title="Exibir como etapas sequenciais (Passo a Passo)"
              @click="setVersionLayoutMode('wizard')"
            >
              📋 Etapas
            </button>
          </div>

          <button
            v-if="editable"
            class="secondary-button"
            type="button"
            @click="openPresetsDrawer"
          >
            <span aria-hidden="true">⚡</span>
            Biblioteca de Presets e Blocos
          </button>

          <div class="view-switcher" role="group" aria-label="Modo de visualização do construtor">
            <button
              type="button"
              :aria-pressed="viewMode === 'split'"
              @click="viewMode = 'split'"
            >
              Dividido
            </button>
            <button
              v-if="editable"
              type="button"
              :aria-pressed="viewMode === 'edit'"
              @click="viewMode = 'edit'"
            >
              Editor
            </button>
            <button
              type="button"
              :aria-pressed="viewMode === 'preview'"
              @click="viewMode = 'preview'"
            >
              Pré-visualização
            </button>
          </div>
        </div>
      </div>

      <div v-if="state.version?.is_published" class="immutability-banner" role="status">
        <div>
          <strong>Esta versão está publicada e imutável.</strong>
          <div>Para editar a estrutura ou incluir novos campos, retorne ao formulário e clique em “Nova versão”.</div>
        </div>
        <RouterLink class="ghost-button" :to="`/forms/${formId}`">Ir para o formulário</RouterLink>
      </div>

      <p v-if="state.error" class="feedback error" role="alert">{{ state.error }}</p>

      <div class="builder-workspace" :class="`mode-${viewMode}`">
        <!-- Coluna 1: Lista de campos atuais agrupados por seções -->
        <div v-if="viewMode !== 'preview'" class="form-card">
          <h2>Estrutura de campos</h2>
          <p class="panel-subtitle" style="margin-bottom: 1rem;">
            {{ editable ? 'Campos organizados em cards lógicos com controle de ordem e largura.' : 'Estrutura congelada desta versão.' }}
          </p>

          <div v-if="!state.fields.length" class="empty-state">
            <p>Nenhum campo cadastrado nesta versão ainda.</p>
          </div>

          <div v-else class="builder-sections-list">
            <div
              v-for="section in groupedBuilderSections"
              :key="section.id"
              class="builder-section-group"
            >
              <div class="builder-section-header">
                <h3>
                  <span>📁 {{ section.title }}</span>
                </h3>
                <span class="mono-badge">{{ section.fields.length }} campo(s)</span>
              </div>

              <ul class="fields-list">
                <FieldListItem
                  v-for="field in section.fields"
                  :key="field.id"
                  :field="field"
                  :editable="editable"
                  :busy="busyIds.has(field.id)"
                  :can-move-up="state.fields.findIndex(f => f.id === field.id) > 0"
                  :can-move-down="state.fields.findIndex(f => f.id === field.id) < state.fields.length - 1"
                  :type-label="typeLabels[field.type] || field.type"
                  :width-label="widthLabels[getFieldWidth(field)] || '100%'"
                  :condition-summary="formatConditionSummary(getFieldCondition(field))"
                  @move-up="moveField(state.fields.findIndex(f => f.id === field.id), -1)"
                  @move-down="moveField(state.fields.findIndex(f => f.id === field.id), 1)"
                  @duplicate="handleDuplicateField(field)"
                  @edit="startEditField(field)"
                  @delete="state.deletingField = field"
                />
              </ul>
            </div>
          </div>
        </div>

        <!-- Coluna 2: Formulário de adição / edição de campo -->
        <FieldEditorForm
          v-if="editable && viewMode !== 'preview'"
          :draft="newField"
          :is-editing="isEditing"
          :saving="state.saving"
          :needs-options="needsOptions"
          :is-file-field="isFileField"
          :existing-sections="existingSections"
          :field-types="fieldTypes"
          :available-condition-targets="availableConditionTargets"
          :condition-operators="conditionOperators"
          :target-field-choices="targetFieldChoices"
          @submit="handleCreateField"
          @cancel-edit="cancelEdit"
        />

        <!-- Coluna 3: Pré-visualização Dinâmica com Grid e Cards -->
        <FieldPreviewPane
          v-if="viewMode === 'split' || viewMode === 'preview'"
          :layout-mode="versionLayoutMode"
          :preview-fields="previewFields"
          :grouped-sections="groupedPreviewSections"
          :current-section="currentPreviewSection"
          :step-index="previewStepIndex"
          :total-steps="totalPreviewSteps"
          :preview-values="previewValues"
          @update:step-index="previewStepIndex = $event"
        />
      </div>

      <!-- Slide-over Drawer: Biblioteca de Presets e Blocos -->
      <PresetsDrawer
        :open="drawerOpen"
        :search="presetSearch"
        :filter-tab="presetFilterTab"
        :block-presets="filteredBlockPresets"
        :field-presets="filteredFieldPresets"
        :inserting-block="insertingBlock"
        :busy-ids="busyIds"
        @close="closePresetsDrawer"
        @update:search="presetSearch = $event"
        @update:filter-tab="presetFilterTab = $event"
        @insert-block="insertBlockDirectly"
        @insert-preset="insertPresetDirectly"
        @apply-preset="applyPresetToEditor"
      />

      <ConfirmDialog
        :open="!!state.deletingField"
        dialog-id="delete-field-confirm"
        title="Remover este campo?"
        :description="state.deletingField ? `O campo “${state.deletingField.label}” (${state.deletingField.name}) será removido da versão em edição.` : ''"
        :confirm-label="state.deleting ? 'Removendo…' : 'Remover campo'"
        tone="danger"
        :busy="state.deleting"
        @confirm="confirmDeleteField"
        @cancel="state.deletingField = null"
      />
    </template>

    <section v-else class="surface-card">
      <p class="feedback error" role="alert">{{ state.error }}</p>
      <button class="ghost-button" type="button" @click="loadData">Tentar novamente</button>
    </section>
  </div>
</template>
