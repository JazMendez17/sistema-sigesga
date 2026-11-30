<script setup>
import { computed } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import { useTheme } from '@/Composables/useTheme'
import { usePageLoading } from '@/Composables/usePageLoading'
import Navbar from '@/Components/Navbar.vue'
import Toast from '@/Components/Toast.vue'
import SkeletonLoader from '@/Components/SkeletonLoader.vue'

useTheme()
const { loading } = usePageLoading()
const page = usePage()

const mostrarRegresar = computed(() => {
  const url = (page.url || '').split('?')[0]
  return url !== '/panel/dashboard' && url !== '/panel'
})

function regresar() {
  if (typeof window !== 'undefined' && window.history.length > 1) {
    window.history.back()
    return
  }
  router.visit(route('panel.dashboard'))
}
</script>

<template>
  <div class="min-h-screen bg-[var(--color-bg)]">
    <div class="fixed top-0 left-0 right-0 z-50 h-1.5" :style="{ backgroundColor: 'var(--color-secondary)' }"></div>
    <Navbar />
    <Toast />

    <main class="min-h-screen pt-16 overflow-x-hidden">
      <div class="p-3 sm:p-5 lg:p-6">
        <div class="page-container mx-auto w-full max-w-6xl min-w-0">
          <div v-if="mostrarRegresar" class="mb-4 flex items-center">
            <button
              type="button"
              @click="regresar"
              class="inline-flex items-center gap-2 rounded-2xl bg-[var(--color-surface)] px-4 py-2 text-xs font-semibold text-[var(--color-text)] shadow-[5px_5px_10px_var(--neumorphic-dark),-5px_-5px_10px_var(--neumorphic-light)] transition-all hover:-translate-x-0.5 hover:text-[var(--color-primary)] active:shadow-[inset_3px_3px_6px_var(--neumorphic-dark),inset_-3px_-3px_6px_var(--neumorphic-light)]"
            >
              <svg class="h-4 w-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.2">
                <path stroke-linecap="round" stroke-linejoin="round" d="M10.5 19.5L3 12m0 0l7.5-7.5M3 12h18" />
              </svg>
              <span>Regresar</span>
            </button>
          </div>
          <template v-if="loading">
            <div class="space-y-6">
              <SkeletonLoader type="title" width="30%" />
              <SkeletonLoader type="text" width="50%" />
              <div class="grid grid-cols-1 md:grid-cols-3 gap-5">
                <SkeletonLoader type="stat-card" v-for="n in 3" :key="n" />
              </div>
              <SkeletonLoader type="card" />
              <div class="space-y-3">
                <SkeletonLoader type="table-row" v-for="n in 6" :key="n" />
              </div>
            </div>
          </template>
          <slot v-else />
        </div>
      </div>
    </main>
  </div>
</template>

<style scoped>
.page-container :deep(.neumorphic-card) {
  max-width: 100% !important;
  width: 100%;
}
</style>