<script setup lang="ts">
import { Deferred, router, usePage } from '@inertiajs/vue3';
import { ChartLine } from '@lucide/vue';
import { computed, ref } from 'vue';
import BlurFade from '@/components/inspira/BlurFade.vue';
import ComboChart from '@/components/restock/ComboChart.vue';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import StockBadgeHint from './StockBadgeHint.vue';
import { CHART_COLORS } from '@/lib/chart';
import { useHomeModules } from '@/lib/homeModules';

// Jualan vs Stok Harian (universal): berat emas dijual setiap hari (bar) dan stok hujung hari (garis), dalam gram
// (rujuk App\Support\HomeSummary\StockTrendFeed) dalam SATU carta dua paksi (ComboChart): jualan di paksi kiri, stok di paksi kanan
// kerana skalanya jauh berbeza (jualan beberapa ribu gram sehari, stok lebih seratus ribu gram).
interface TrendRow {
    date: string;
    label: string;
    sold_g: number;
    in_g: number;
    in_supplier_g: number;
    in_other_g: number;
    in_transfer_g: number;
    stock_g: number | null;
    estimate: boolean;
}

interface Trend {
    scope_label: string;
    days: number;
    from: string;
    to: string;
    rows: TrendRow[];
    sold_total_g: number;
    sold_avg_g: number;
    in_total_g: number;
    in_basis: 'company' | 'branch';
    in_types: { key: 'supplier' | 'other' | 'transfer'; label: string; g: number }[];
    stock_latest_g: number | null;
    stock_change_g: number | null;
    has_estimate: boolean;
    real_from: string | null;
    estimate_to: string | null;
}

const page = usePage<{ trendDays?: number; trendStore?: string | null; trendStores?: string[]; period?: string; rankingPeriod?: string; universalStockTrend?: Trend | null }>();
const { has, orderStyle } = useHomeModules();
const enabled = computed(() => has('u_stock_trend'));
const data = computed(() => page.props.universalStockTrend ?? null);
const loading = ref(false);

const DAY_OPTIONS = [30, 60, 90];
const days = computed(() => page.props.trendDays ?? 30);

const grams = (value: number | null): string => (value === null ? '-' : value.toLocaleString('en-MY', { maximumFractionDigits: 0 }) + ' g');
const signed = (value: number | null): string => (value === null ? '-' : (value > 0 ? '+' : '') + grams(value));

const salesSeries = { key: 'sold_g', label: 'Jualan (g)', color: CHART_COLORS.sold };
const stockInSeries = { key: 'in_g', label: 'Stok masuk (g)', color: CHART_COLORS.stockIn };
// Pecahan jenis stok masuk (tooltip sahaja; bar tetap satu).
const stockInDetails = [
    { key: 'in_supplier_g', label: 'Supplier', color: CHART_COLORS.stockIn },
    { key: 'in_other_g', label: 'Bukan supplier', color: '#a3e635' },
    { key: 'in_transfer_g', label: 'Transfer masuk', color: '#14b8a6' },
];
const stockSeries = { key: 'stock_g', label: 'Stok (g)', color: CHART_COLORS.stock };
// Skop terpilih tanpa anggaran: stok hanya ada dari hari snapshot sebenar pertama (bertambah satu titik setiap hari).
const dmy = (iso: string | null): string => (iso ? iso.split('-').reverse().join('/') : '');
const isAllScope = computed(() => (data.value?.scope_label ?? '') === 'Semua cawangan');

// Lencana kesahihan stok: sebenar (snapshot harian) vs anggaran (dibina semula) - dengan penerangan pada hover.
const realHint = computed(() => ({
    title: 'Stok sebenar',
    body: `Dari ${dmy(data.value?.real_from ?? null)}, stok setiap hari diambil daripada snapshot harian cermin JEMiSys (selepas segerak pagi), jadi nilainya tepat.`,
    tip: 'Jumlah ini mengecualikan bar emas dan barang dalam transit bagi pilihan cawangan; "Semua cawangan" termasuk transit.',
}));
const estimateHint = computed(() => ({
    title: 'Stok anggaran',
    body: isAllScope.value
        ? 'Dibina semula daripada tarikh stock-in dan tarikh jual setiap keping. Cukup baik untuk melihat corak, tetapi pemulangan dan stock-out lama tidak dapat dikesan.'
        : 'Dibina semula daripada tarikh keping diterima di cawangan ini dan tarikh jual. Keping yang pernah di cawangan ini tetapi sudah dipindah keluar tidak dikira, jadi nilai lama mungkin terlalu rendah.',
    tip: 'Jangan guna angka anggaran sebagai angka rasmi. Tooltip menanda "(anggaran)" pada hari berkenaan.',
}));

// Penerangan "stok masuk": takrif bergantung pada skop (semua cawangan = pembelian baharu; satu cawangan = semua penerimaan).
const stockInHint = computed(() =>
    data.value?.in_basis === 'branch'
        ? {
              title: 'Stok masuk · cawangan',
              body: 'Berat emas yang diterima di cawangan dalam skop pada hari itu, termasuk transfer masuk daripada cawangan lain / HQ (ikut tarikh diterima).',
              tip: 'Jenis: Supplier (dibeli daripada supplier), Bukan supplier (tiada kod supplier, cth. kemasukan manual / keping masuk semula) dan Transfer masuk (diterima selepas hari ia dibeli). Bila memilih beberapa cawangan, transfer antara cawangan itu dikira di kedua-duanya. Pilih "Semua cawangan" untuk melihat pembelian baharu syarikat sahaja.',
          }
        : {
              title: 'Stok masuk · syarikat',
              body: 'Berat emas barang baharu yang masuk syarikat pada hari itu (ikut tarikh pembelian keping). Transfer antara cawangan tidak dikira kerana ia hanya memindahkan stok dalam syarikat.',
              tip: 'Jenis: Supplier dan Bukan supplier (tiada kod supplier, cth. kemasukan manual / keping masuk semula). Pilih satu cawangan untuk melihat semua penerimaan di cawangan itu, termasuk transfer masuk.',
          },
);

// Ringkasan di kepala kad (kanan).
const stats = computed(() => {
    const d = data.value;

    if (!d) {
        return [];
    }

    return [
        { label: `Jualan ${d.days} hari`, value: grams(d.sold_total_g), tone: 'text-[var(--h-fg)]' },
        { label: 'Purata sehari', value: grams(d.sold_avg_g), tone: 'text-[var(--h-fg)]' },
        { label: `Stok masuk ${d.days} hari`, value: grams(d.in_total_g), tone: 'text-[var(--h-good)]', sub: d.in_types.filter((type) => type.g > 0).map((type) => `${type.label} ${type.g.toLocaleString('en-MY', { maximumFractionDigits: 0 })}`).join(' · ') },
        { label: 'Stok terkini', value: grams(d.stock_latest_g), tone: 'text-[var(--h-fg)]' },
        { label: 'Perubahan stok', value: signed(d.stock_change_g), tone: (d.stock_change_g ?? 0) < 0 ? 'text-[var(--h-warn)]' : 'text-[var(--h-good)]' },
    ];
});
const hasStock = computed(() => data.value?.rows.some((row) => row.stock_g !== null) ?? false);

// Dua paksi (stok di paksi kanan) ATAU satu paksi (skala sama bermula dari 0).
const dualAxis = ref(true);

const store = computed(() => page.props.trendStore ?? '');
const storeOptions = computed(() => page.props.trendStores ?? []);

// Tukar tempoh / cawangan: muat semula modul ini sahaja; parameter lain (tempoh Jualan & Stok, ranking) dikekalkan.
function reload(params: { days?: number; store?: string }): void {
    const nextStore = params.store ?? store.value;

    router.get(
        '/home',
        {
            trend_days: params.days ?? days.value,
            trend_store: nextStore === '' ? undefined : nextStore,
            period: page.props.period,
            ranking_period: page.props.rankingPeriod,
        },
        {
            only: ['universalStockTrend', 'trendDays', 'trendStore'],
            preserveState: true,
            preserveScroll: true,
            replace: true,
            onStart: () => (loading.value = true),
            onFinish: () => (loading.value = false),
        },
    );
}
</script>

<template>
    <section v-if="enabled" id="section-u-stock-trend" class="flex flex-col gap-3" :style="orderStyle('u_stock_trend')">
        <BlurFade class="flex items-center gap-3">
            <h2 class="flex items-center gap-2 text-xs font-medium uppercase tracking-[0.18em] text-[var(--h-muted)]">
                <ChartLine class="size-3.5 text-[var(--h-gold)]" />
                Jualan vs Stok Harian
            </h2>
            <span v-if="data" class="rounded-full bg-[var(--h-fill)] px-2 py-0.5 text-[10px] font-medium text-[var(--h-soft)]">{{ data.scope_label }}</span>
            <span class="h-px flex-1 bg-[var(--h-line)]" />
            <NativeSelect
                v-if="storeOptions.length > 1"
                :model-value="store"
                class="h-8 w-auto min-w-36 text-xs"
                aria-label="Cawangan carta"
                :disabled="loading"
                @update:model-value="(value) => reload({ store: String(value ?? '') })"
            >
                <NativeSelectOption value="">Semua cawangan</NativeSelectOption>
                <NativeSelectOption v-for="option in storeOptions" :key="option" :value="option">{{ option }}</NativeSelectOption>
            </NativeSelect>
            <div class="flex items-center gap-1 rounded-full bg-[var(--h-fill)] p-0.5" role="group" aria-label="Tempoh carta">
                <button
                    v-for="option in DAY_OPTIONS"
                    :key="option"
                    type="button"
                    class="rounded-full px-2.5 py-1 text-xs transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-[var(--h-gold)]"
                    :class="option === days ? 'bg-[var(--h-gold2)]/30 text-[var(--h-fg)]' : 'text-[var(--h-soft)] hover:text-[var(--h-fg)]'"
                    :aria-pressed="option === days"
                    :disabled="loading"
                    @click="reload({ days: option })"
                >
                    {{ option }} hari
                </button>
            </div>
        </BlurFade>

        <Deferred data="universalStockTrend">
            <template #fallback>
                <div class="flex flex-col gap-4 rounded-lg border border-[var(--h-line)] p-5">
                    <Skeleton class="h-6 w-72 bg-[var(--h-line)]" />
                    <Skeleton class="h-44 w-full bg-[var(--h-line)]" />
                    <Skeleton class="h-44 w-full bg-[var(--h-line)]" />
                </div>
            </template>

            <BlurFade v-if="data" :delay="0.05">
                <div class="overflow-hidden rounded-lg border border-[var(--h-line)] bg-[var(--h-panel)] transition-opacity" :class="loading && 'opacity-60'">
                    <!-- Kepala kad: huraian di kiri, empat ringkasan di kanan (dipisah garis), seperti kad carta shadcn. -->
                    <div class="flex flex-col lg:flex-row">
                        <div class="flex flex-1 flex-col justify-center gap-2 px-5 py-4">
                            <div class="flex flex-col gap-0.5">
                                <span class="text-sm font-medium text-[var(--h-fg)]">Jualan, stok masuk dan stok emas harian</span>
                                <span class="text-xs text-[var(--h-muted)]">{{ data.from }} - {{ data.to }} · gram, bar emas dikecualikan</span>
                            </div>
                            <div class="flex flex-wrap items-center gap-2 text-[11px]">
                                <StockBadgeHint :text="data.in_basis === 'branch' ? 'Stok masuk · cawangan' : 'Stok masuk · syarikat'" badge-class="bg-[var(--h-fill)] text-[var(--h-soft)]" :hint="stockInHint" />
                                <StockBadgeHint
                                    v-if="data.estimate_to"
                                    :text="`Anggaran · ${data.rows[0] ? dmy(data.rows[0].date) : ''} - ${dmy(data.estimate_to)}`"
                                    badge-class="bg-[var(--h-warn)]/20 text-[var(--h-warn)]"
                                    :hint="estimateHint"
                                />
                                <StockBadgeHint
                                    v-if="data.real_from"
                                    :text="`Sebenar · sejak ${dmy(data.real_from)}`"
                                    badge-class="bg-[var(--h-good)]/20 text-[var(--h-good)]"
                                    :hint="realHint"
                                />
                            </div>
                        </div>

                        <dl class="grid grid-cols-2 border-t border-[var(--h-line)] sm:grid-cols-5 lg:flex lg:border-t-0">
                            <div v-for="(stat, index) in stats" :key="stat.label" class="flex min-w-32 flex-col justify-center gap-1 border-[var(--h-line)] px-5 py-4 lg:border-l" :class="[index % 2 === 1 && 'border-l', index > 0 && 'sm:border-l', index >= 2 && 'border-t sm:border-t-0 lg:border-t-0']">
                                <dt class="text-xs text-[var(--h-muted)]">{{ stat.label }}</dt>
                                <dd class="text-xl font-medium tabular-nums leading-none" :class="stat.tone">{{ stat.value }}</dd>
                                <dd v-if="stat.sub" class="max-w-40 text-[10px] leading-tight text-[var(--h-muted)]">{{ stat.sub }}</dd>
                            </div>
                        </dl>
                    </div>

                    <div class="flex flex-col gap-3 border-t border-[var(--h-line)] p-5">
                        <label class="flex items-center justify-end gap-2 text-xs text-[var(--h-soft)]">
                            <Switch v-model="dualAxis" aria-label="Dua paksi" />
                            Dua paksi
                        </label>
                        <ComboChart :data="data.rows" x-key="label" :bar="salesSeries" :bar2="stockInSeries" :bar2-details="stockInDetails" :line="stockSeries" soft-area :height="280" :single-axis="!dualAxis" estimate-key="estimate" />
                        <p v-if="!hasStock" class="text-center text-xs text-[var(--h-muted)]">
                            Belum ada sejarah stok bagi skop ini. Snapshot harian bermula selepas segerak seterusnya.
                        </p>
                    </div>
                </div>
            </BlurFade>
        </Deferred>
    </section>
</template>
