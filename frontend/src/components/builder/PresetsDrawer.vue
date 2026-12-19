<script setup>
defineProps({
  open: { type: Boolean, default: false },
  search: { type: String, default: '' },
  filterTab: { type: String, default: 'all' },
  blockPresets: { type: Array, default: () => [] },
  fieldPresets: { type: Array, default: () => [] },
  insertingBlock: { type: Boolean, default: false },
  busyIds: { type: Object, required: true },
})

defineEmits(['close', 'update:search', 'update:filter-tab', 'insert-block', 'insert-preset', 'apply-preset'])
</script>

<template>
  <div
    v-if="open"
    class="drawer-backdrop"
    @click="$emit('close')"
  >
    <aside
      class="drawer-panel"
      role="dialog"
      aria-modal="true"
      aria-labelledby="drawer-title"
      @click.stop
      @keydown.escape="$emit('close')"
    >
      <div class="drawer-header">
        <div>
          <h2 id="drawer-title" class="drawer-title">Biblioteca de Presets e Blocos</h2>
          <p class="drawer-subtitle">
            Acelere a construção do formulário com campos brasileiros padronizados e seções prontas.
          </p>
        </div>
        <button
          class="ghost-button icon-button"
          type="button"
          aria-label="Fechar gaveta de presets"
          @click="$emit('close')"
        >
          <span aria-hidden="true">✕</span>
        </button>
      </div>

      <div class="drawer-search">
        <label for="drawer-search-input" class="sr-only">Pesquisar presets e blocos</label>
        <input
          id="drawer-search-input"
          :value="search"
          type="search"
          placeholder="Buscar por CPF, CEP, endereço, satisfação…"
          @input="$emit('update:search', $event.target.value)"
        />
        <div class="drawer-tabs" role="tablist" aria-label="Filtrar por tipo de preset">
          <button
            type="button"
            role="tab"
            :aria-selected="filterTab === 'all'"
            :class="{ active: filterTab === 'all' }"
            @click="$emit('update:filter-tab', 'all')"
          >
            Todos
          </button>
          <button
            type="button"
            role="tab"
            :aria-selected="filterTab === 'blocks'"
            :class="{ active: filterTab === 'blocks' }"
            @click="$emit('update:filter-tab', 'blocks')"
          >
            Blocos Prontos
          </button>
          <button
            type="button"
            role="tab"
            :aria-selected="filterTab === 'presets'"
            :class="{ active: filterTab === 'presets' }"
            @click="$emit('update:filter-tab', 'presets')"
          >
            Campos Individuais
          </button>
        </div>
      </div>

      <div class="drawer-body">
        <section
          v-if="filterTab === 'all' || filterTab === 'blocks'"
          class="drawer-section"
          aria-labelledby="heading-blocks"
        >
          <div class="card-heading" style="margin-bottom: 0.35rem;">
            <h3 id="heading-blocks" class="drawer-section-heading">Blocos Prontos (Inserção em Grupo)</h3>
            <span class="mono-badge">{{ blockPresets.length }}</span>
          </div>
          <p class="drawer-section-hint">
            Adiciona múltiplos campos configurados sequencialmente com apenas 1 clique.
          </p>

          <div class="drawer-grid">
            <article
              v-for="block in blockPresets"
              :key="block.id"
              class="preset-card block-card"
            >
              <div class="preset-card-header">
                <div>
                  <h4 class="preset-card-title">{{ block.name }}</h4>
                  <span class="preset-badge">{{ block.badge }}</span>
                </div>
              </div>
              <p class="preset-card-desc">{{ block.description }}</p>
              <div class="preset-card-preview-tags">
                <span v-for="f in block.fields" :key="f.name" class="preset-field-tag">
                  {{ f.label }} ({{ f.width === 'half' ? '50%' : (f.width === 'third' ? '33%' : '100%') }})
                </span>
              </div>
              <div class="preset-card-actions">
                <button
                  class="primary-button btn-sm"
                  type="button"
                  :disabled="insertingBlock"
                  @click="$emit('insert-block', block)"
                >
                  {{ insertingBlock ? 'Adicionando…' : `+ Inserir Bloco (${block.fields.length} campos)` }}
                </button>
              </div>
            </article>
          </div>
        </section>

        <section
          v-if="filterTab === 'all' || filterTab === 'presets'"
          class="drawer-section"
          aria-labelledby="heading-presets"
        >
          <div class="card-heading" style="margin-bottom: 0.35rem;">
            <h3 id="heading-presets" class="drawer-section-heading">Campos Individuais Especializados</h3>
            <span class="mono-badge">{{ fieldPresets.length }}</span>
          </div>
          <p class="drawer-section-hint">
            Campos prontos para uso com identificadores limpos e tipos corretos.
          </p>

          <div class="drawer-grid">
            <article
              v-for="preset in fieldPresets"
              :key="preset.id"
              class="preset-card"
            >
              <div class="preset-card-header">
                <div>
                  <h4 class="preset-card-title">{{ preset.label }}</h4>
                  <span class="preset-badge">{{ preset.badge }}</span>
                </div>
                <code class="preset-slug">{{ preset.name }}</code>
              </div>
              <p class="preset-card-desc">{{ preset.description }}</p>
              <div class="preset-card-actions">
                <button
                  class="primary-button btn-sm"
                  type="button"
                  :disabled="busyIds.has('preset:' + preset.id)"
                  title="Inserir diretamente na versão"
                  @click="$emit('insert-preset', preset)"
                >
                  + Inserir
                </button>
                <button
                  class="ghost-button btn-sm"
                  type="button"
                  title="Carregar no editor para ajustar antes de salvar"
                  @click="$emit('apply-preset', preset)"
                >
                  Carregar no editor
                </button>
              </div>
            </article>
          </div>
        </section>
      </div>
    </aside>
  </div>
</template>
