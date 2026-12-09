<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import ImagePreview from '@/components/ImagePreview.vue';
import SpotlightCard from '@/components/inspira/SpotlightCard.vue';
import StockBadgeHint from './StockBadgeHint.vue';
import type { BranchOverview, OverviewRow, PeriodOption, StockTone } from './types';
import { SOURCE_BADGE_CLASS, STOCK_BADGE_CLASS, sourceLabel, stockLabel } from './types';

// Satu kad utk jualan & stok: kepala dgn ringkasan, tab "Terlaris" / "Perlu restock", kawalan tempoh (segmen) dan jadual ringkas
// (Design | Jualan | Stok | Tindakan - atas desktop; baris bertindan atas skrin sempit). Setiap baris bawa jualan, stok semasa, transit dan - bila patut
// direstock - jumlah cadangan + sumber stok (HQ / cawangan lain / perlu order). Warna ikut token tema /home (--h-*).
const props = defineProps<{
    data: BranchOverview;
    periods: PeriodOption[];
    period: string;
    // Pautan "Minta stok" - tiada utk modul universal (banyak cawangan).
    requestUrl?: string | null;
    loading?: boolean;
}>();

const emit = defineEmits<{ change: [period: string] }>();

type View = 'top' | 'restock';

const COLLAPSED_ROWS = 10;

const view = ref<View>('top');
const expanded = ref(false);

const allRows = computed(() => (view.value === 'top' ? props.data.top : props.data.restock));
const rows = computed(() => (expanded.value ? allRows.value : allRows.value.slice(0, COLLAPSED_ROWS)));

const num = (value: number) => value.toLocaleString('en-MY', { maximumFractionDigits: 0 });

const tabs = computed(() => [
    { key: 'top' as View, label: 'Terlaris' },
    { key: 'restock' as View, label: 'Perlu restock', count: props.data.restock_total },
]);

function selectView(key: View): void {
    view.value = key;
    expanded.value = false;
}

// Ringkasan kepala kad (jualan design terlaris dlm tempoh ini + bilangan yang perlu direstock).
const stats = computed(() => [
    { label: 'Pcs terjual (terlaris)', value: num(props.data.top.reduce((sum, row) => sum + row.pieces, 0)), tone: 'text-[var(--h-fg)]' },
    { label: 'Berat jualan', value: num(props.data.top.reduce((sum, row) => sum + row.grams, 0)) + ' g', tone: 'text-[var(--h-fg)]' },
    { label: 'Perlu restock', value: num(props.data.restock_total), tone: props.data.restock_total > 0 ? 'text-[var(--h-warn)]' : 'text-[var(--h-good)]' },
    { label: 'Stok habis', value: num(props.data.top.filter((row) => row.stock_here <= 0).length), tone: props.data.top.some((row) => row.stock_here <= 0) ? 'text-[var(--h-bad)]' : 'text-[var(--h-good)]' },
]);

const maxPieces = computed(() => Math.max(...allRows.value.map((row) => row.pieces), 1));
const salesWidth = (row: OverviewRow): string => (row.pieces / maxPieces.value) * 100 + '%';

const TONE_BAR: Record<StockTone, string> = {
    bad: 'bg-[var(--h-bad)]',
    warn: 'bg-[var(--h-warn)]',
    good: 'bg-[var(--h-good)]',
};

// Bar stok = stok semasa berbanding sasaran (1.5 bulan jualan); tak melebihi penuh.
const stockWidth = (row: OverviewRow): string => (row.target > 0 ? Math.min((row.stock_here / row.target) * 100, 100) : row.stock_here > 0 ? 100 : 0) + '%';

const TONE_TEXT: Record<StockTone, string> = {
    bad: 'Habis - tiada stok di cawangan ini.',
    warn: 'Rendah - 2 unit atau kurang.',
    good: 'Mencukupi.',
};

function stockHint(row: OverviewRow) {
    return {
        title: `${stockLabel(row.stock_here)} · sasaran ${row.target}`,
        body: `${TONE_TEXT[row.stock_tone]} Sasaran ialah kelajuan jualan x 1.5 bulan; bar menunjukkan stok semasa berbanding sasaran.`,
        tip: row.incoming > 0 ? `${row.incoming} unit lagi dalam transit ke sini (tidak dikira dalam stok).` : null,
    };
}

const SOURCE_TEXT: Record<OverviewRow['source'], string> = {
    hq: 'Stok HQ mencukupi untuk transfer ke sini. Buat permintaan transfer daripada HQ.',
    branches: 'HQ tiada stok, tetapi cawangan lain ada. Buat permintaan transfer antara cawangan.',
    order: 'Tiada stok di HQ atau cawangan lain. Perlu order baharu kepada pembekal.',
};

function sourceHint(row: OverviewRow) {
    return {
        title: sourceLabel(row),
        body: SOURCE_TEXT[row.source],
        tip: `Cadangan restock +${row.need} unit (sasaran ${row.target}, stok semasa ${row.stock_here}${row.incoming > 0 ? `, transit ${row.incoming}` : ''}).`,
    };
}

const COLUMNS = 'md:grid-cols-[2rem_minmax(0,1fr)_10rem_11rem_13rem]';
</script>

<template>
    <SpotlightCard class="rounded-lg border border-[var(--h-line)] bg-[var(--h-panel)] transition-opacity" :class="loading ? 'opacity-60' : ''">
        <div class="flex flex-col">
            <!-- Kepala kad: huraian di kiri, empat ringkasan di kanan (dipisah garis). -->
            <div class="flex flex-col lg:flex-row">
                <div class="flex flex-1 flex-col justify-center gap-0.5 px-5 py-4">
                    <span class="text-sm font-medium text-[var(--h-fg)]">Jualan &amp; stok design</span>
                    <span class="text-xs text-[var(--h-muted)]">{{ data.period_label }} · sejak {{ data.since }}</span>
                </div>

                <dl class="grid grid-cols-2 border-t border-[var(--h-line)] sm:grid-cols-4 lg:flex lg:border-t-0">
                    <div
                        v-for="(stat, index) in stats"
                        :key="stat.label"
                        class="flex min-w-32 flex-col justify-center gap-1 border-[var(--h-line)] px-5 py-4 lg:border-l"
                        :class="[index % 2 === 1 && 'border-l', index > 0 && 'sm:border-l', index >= 2 && 'border-t sm:border-t-0 lg:border-t-0']"
                    >
                        <dt class="text-xs text-[var(--h-muted)]">{{ stat.label }}</dt>
                        <dd class="text-xl font-medium leading-none tabular-nums" :class="stat.tone">{{ stat.value }}</dd>
                    </div>
                </dl>
            </div>

            <!-- Kawalan: tab paparan di kiri; tempoh (segmen) dan "Minta stok" di kanan. -->
            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-[var(--h-line)] px-5 py-3">
                <div role="tablist" aria-label="Paparan jualan dan stok" class="flex gap-1 rounded-full bg-[var(--h-fill)] p-1">
                    <button
                        v-for="tab in tabs"
                        :key="tab.key"
                        type="button"
                        role="tab"
                        :aria-selected="view === tab.key"
                        class="rounded-full px-4 py-1.5 text-sm transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-[var(--h-gold)]"
                        :class="view === tab.key ? 'bg-[var(--h-gold2)]/25 text-[var(--h-fg)]' : 'text-[var(--h-muted)] hover:text-[var(--h-fg)]'"
                        @click="selectView(tab.key)"
                    >
                        {{ tab.label }}
                        <span v-if="tab.count !== undefined" class="ml-1 text-xs tabular-nums text-[var(--h-muted)]">{{ tab.count }}</span>
                    </button>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <div role="group" aria-label="Tempoh jualan" class="flex items-center gap-1 rounded-full bg-[var(--h-fill)] p-0.5">
                        <button
                            v-for="p in periods"
                            :key="p.value"
                            type="button"
                            class="rounded-full px-2.5 py-1 text-xs transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-[var(--h-gold)] disabled:opacity-50"
                            :class="p.value === period ? 'bg-[var(--h-gold2)]/30 text-[var(--h-fg)]' : 'text-[var(--h-soft)] hover:text-[var(--h-fg)]'"
                            :aria-pressed="p.value === period"
                            :disabled="loading"
                            @click="p.value !== period && emit('change', p.value)"
                        >
                            {{ p.label }}
                        </button>
                    </div>
                    <Link
                        v-if="requestUrl"
                        :href="requestUrl"
                        class="rounded-full bg-[var(--h-fill)] px-3 py-1.5 text-xs text-[var(--h-soft)] transition-colors hover:bg-[var(--h-gold2)]/20 hover:text-[var(--h-fg)] focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-[var(--h-gold)]"
                    >
                        Minta stok
                    </Link>
                </div>
            </div>

            <p class="border-t border-[var(--h-line)] px-5 py-2 text-xs text-[var(--h-muted)]">
                <template v-if="view === 'top'">Maksimum 20 design terlaris mengikut bilangan pcs terjual.</template>
                <template v-else>Laris dalam {{ data.period_label.toLowerCase() }} terakhir, stok (termasuk transit) di bawah sasaran 1.5 bulan jualan.</template>
            </p>

            <!-- Jadual ringkas: pengepala hanya pada desktop. -->
            <div class="flex flex-col border-t border-[var(--h-line)]">
                <div class="hidden items-center gap-4 border-b border-[var(--h-line)] px-5 py-2 text-[11px] uppercase tracking-wider text-[var(--h-faint)] md:grid" :class="COLUMNS">
                    <span class="text-right">#</span>
                    <span>Design</span>
                    <span>Jualan</span>
                    <span>Stok</span>
                    <span>{{ view === 'restock' ? 'Tindakan' : '' }}</span>
                </div>

                <p v-if="allRows.length === 0" class="px-5 py-4 text-sm text-[var(--h-muted)]">
                    <template v-if="view === 'top'">Tiada jualan design dalam tempoh ini.</template>
                    <template v-else>Tiada cadangan restock - stok design laris mencukupi.</template>
                </p>

                <div
                    v-for="(row, index) in rows"
                    :key="view + row.code"
                    class="grid grid-cols-[2rem_minmax(0,1fr)] items-center gap-x-4 gap-y-3 border-b border-[var(--h-line)] px-5 py-3 last:border-b-0"
                    :class="COLUMNS"
                >
                    <span class="text-right text-xs tabular-nums text-[var(--h-faint)]">{{ index + 1 }}</span>

                    <div class="flex min-w-0 items-center gap-3">
                        <ImagePreview v-if="row.image_url" :src="row.image_url" :alt="row.name" class="size-12 shrink-0 rounded" />
                        <div v-else class="flex size-12 shrink-0 items-center justify-center rounded bg-[var(--h-fill)] text-[10px] text-[var(--h-faint)]">Tiada imej</div>
                        <div class="flex min-w-0 flex-col gap-0.5">
                            <span class="truncate text-sm font-medium">{{ row.name }}</span>
                            <span class="truncate text-xs text-[var(--h-muted)]">
                                {{ row.code }}<template v-if="row.category"> · {{ row.category }}</template>
                            </span>
                        </div>
                    </div>

                    <!-- Jualan: pcs besar + gram & RM kecil + bar relatif kepada design teratas. -->
                    <div class="col-start-2 flex flex-col gap-1 md:col-start-auto">
                        <span class="text-sm tabular-nums">
                            <strong class="text-base font-medium text-[var(--h-fg)]">{{ num(row.pieces) }}</strong>
                            <span class="text-xs text-[var(--h-muted)]"> pcs</span>
                            <span class="text-xs text-[var(--h-muted)]"> · {{ row.grams.toFixed(1) }} g</span>
                        </span>
                        <span class="h-1 overflow-hidden rounded-full bg-[var(--h-line)]">
                            <span class="block h-full rounded-full bg-[var(--h-gold2)]" :style="{ width: salesWidth(row) }" />
                        </span>
                    </div>

                    <!-- Stok: lencana (hover = penerangan), bar berbanding sasaran, dan transit. -->
                    <div class="col-start-2 flex flex-col gap-1 md:col-start-auto">
                        <span class="flex items-center gap-2">
                            <StockBadgeHint :text="stockLabel(row.stock_here)" :badge-class="STOCK_BADGE_CLASS[row.stock_tone]" :hint="stockHint(row)" />
                            <span class="text-xs tabular-nums text-[var(--h-muted)]">/ sasaran {{ row.target }}</span>
                        </span>
                        <span class="h-1 overflow-hidden rounded-full bg-[var(--h-line)]">
                            <span class="block h-full rounded-full" :class="TONE_BAR[row.stock_tone]" :style="{ width: stockWidth(row) }" />
                        </span>
                        <span v-if="row.incoming > 0" class="text-[11px] text-[var(--h-muted)]">+{{ row.incoming }} dalam transit</span>
                    </div>

                    <!-- Tindakan (tab Perlu restock sahaja): cadangan jumlah + sumber stok. -->
                    <div v-if="view === 'restock' && row.suggest" class="col-start-2 flex flex-wrap items-center gap-2 md:col-start-auto">
                        <span class="text-sm font-medium tabular-nums text-[var(--h-gold)]">Restock +{{ row.need }}</span>
                        <StockBadgeHint :text="sourceLabel(row)" :badge-class="SOURCE_BADGE_CLASS[row.source]" :hint="sourceHint(row)" />
                    </div>
                    <span v-else class="hidden md:block" />
                </div>

                <button
                    v-if="allRows.length > COLLAPSED_ROWS"
                    type="button"
                    class="border-t border-[var(--h-line)] px-5 py-2.5 text-xs text-[var(--h-soft)] transition-colors hover:text-[var(--h-fg)] focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-inset focus-visible:ring-[var(--h-gold)]"
                    @click="expanded = !expanded"
                >
                    {{ expanded ? 'Tunjuk lebih sedikit' : `Tunjuk semua ${allRows.length} design` }}
                </button>
            </div>

            <p v-if="data.synced_at" class="border-t border-[var(--h-line)] px-5 py-2 text-[11px] text-[var(--h-faint)]">Data JEMiSys setakat {{ data.synced_at }}</p>
        </div>
    </SpotlightCard>
</template>
