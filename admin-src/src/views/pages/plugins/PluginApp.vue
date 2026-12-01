<script setup>
import { computed, markRaw, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import KIcon from '@/components/KIcon.vue'
import { pluginView } from '@/lib/plugins'
import { useSessionStore } from '@/stores/session'
import { useSiteStore } from '@/stores/site'

/**
 * La schermata a schermo intero di un plugin (vista con "layout": "full", docs/2.0/plugin.md, 6):
 * niente barra laterale né barra in alto dell'editor. Il plugin disegna la sua cornice, con il
 * ritorno all'editor (#/), e riceve il resto dell'indirizzo in `path` per le sue sottopagine.
 */
const route = useRoute()
const router = useRouter()
const session = useSessionStore()
const site = useSiteStore()

const plugin = computed(() => session.data?.plugins?.active?.find((p) => p.name === route.params.name) || null)
const view = computed(() => plugin.value?.views?.find((v) => v.layout === 'full') || null)
const path = computed(() => [].concat(route.params.sub || []).join('/'))
const component = ref(null)
const error = ref('')
const editorTitle = document.title
onBeforeUnmount(() => (document.title = editorTitle))

/** Porta a una sottopagina del plugin: go('calendario'), go('') per la prima. */
function go(sub = '', query = {}) {
  return router.push({ name: 'plugin-app', params: { name: route.params.name, sub: String(sub).split('/').filter(Boolean) }, query })
}

watch(
  [plugin, view],
  async () => {
    component.value = null
    error.value = ''
    if (!plugin.value || !view.value) {
      error.value = 'Questo plugin non è acceso o non ha una schermata a schermo intero.'
      return
    }
    document.title = `${view.value.title} · Kris`
    try {
      component.value = markRaw(await pluginView(plugin.value, view.value.name))
    } catch (e) {
      error.value = `La schermata del plugin non si carica: ${e.message}`
    }
  },
  { immediate: true }
)

// I dati del sito (pagine, lingue) servono anche qui, come nel layout dell'editor
onMounted(() => {
  if (!site.loaded) site.load().catch(() => {})
})
</script>

<template>
  <main id="main" class="plugin-app" tabindex="-1">
    <div v-if="error" class="container">
      <p><router-link class="btn btn-white btn-small" to="/"><KIcon name="back" />Torna all'editor</router-link></p>
      <div class="alert alert-error" role="alert"><KIcon name="warning" /><p>{{ error }}</p></div>
    </div>
    <p v-else-if="!component" class="container muted">Carico…</p>
    <component :is="component" v-else :plugin="plugin" :view="view.name" :path="path" :query="route.query" :go="go" />
  </main>
</template>
