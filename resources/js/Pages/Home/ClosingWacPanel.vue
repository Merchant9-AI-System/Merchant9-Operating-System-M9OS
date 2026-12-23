<script setup lang="ts">
import { Deferred, useForm, usePage } from '@inertiajs/vue3';
import { Coins, Pencil } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import BlurFade from '@/components/inspira/BlurFade.vue';
import SpotlightCard from '@/components/inspira/SpotlightCard.vue';
import BarsChart from '@/components/restock/BarsChart.vue';
import LinesChart from '@/components/restock/LinesChart.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Skeleton } from '@/components/ui/skeleton';
import { CHART_COLORS } from '@/lib/chart';
import { useHomeModules } from '@/lib/homeModules';
import { cn } from '@/lib/utils';

// Closing Stok & WAC (CEO dan head finance; rujuk App\Support\HomeSummary\ClosingWacFeed): ganti Excel "Stock - All ... (Summary)". Jawapan dahulu
// (Total Closing berbanding had Total WAC), kemudian empat kad (berat, harga purata, WAC, Non-Weight), jadual holder dan pecahan pool WAC. Pandangan
// All Stock (lalai, dipaparkan dahulu) atau Own Stock (tolak consignment). Lencana menunjukkan apa yang anggaran dan apa yang daripada JEMiSys.
interface View {
    weight: number;
    average_price: number;
    wac: number;
    non_weight: number;
    total_closing: number;
    over_limit_by: number;
    max_stock_weight: number;
    reduce_by_g: number;
    book_cost: number;
    difference: number;
}

interface HolderFigures {
    weight: number;
    cost: number;
    non_weight: number;
}

interface PurchaseRow {
    jobsheets: number;
    weight: number;
    cost: number;
}

interface PoolMonth {
    label: string;
    from: string;
    to: string;
    jewellery: PurchaseRow;
    gold_bar: PurchaseRow;
    c9: PurchaseRow;
    labour_only: PurchaseRow;
}

interface ClosingWac {
    available: boolean;
    stock_as_of?: string | null;
    max_total?: number;
    used_gold?: {
        available: boolean;
        report: { month: string; gross: number; net: number; exported_at: string; exported_by: string; stale: boolean } | null;
    };
    limit_history?: { old: number | null; new: number; remark: string; by: string | null; at: string }[];
    views?: { own: View; all: View };
    holders?: { holder: string; all: HolderFigures; own: HolderFigures }[];
    pool?: {
        opening: { weight: number; cost: number };
        base: { weight: number; cost: number; as_of: string };
        months: PoolMonth[];
        total: { weight: number; cost: number };
        average_price: number;
    };
    flags?: {
        consignment_estimate: boolean;
        consignment_weight: number;
        purchase_available: boolean;
        purchase_base_as_of: string;
        purchase_jobsheets: number;
    };
}

const page = usePage<{ closingWac?: ClosingWac | null }>();
const { has, orderStyle } = useHomeModules();
const enabled = computed(() => has('closing_wac'));
const data = computed(() => page.props.closingWac ?? null);

const mode = ref<'own' | 'all'>('all');
const poolOpen = ref(false);

// Ubah had maksimum Total WAC (rujuk ClosingWacLimitController): disimpan dengan catatan wajib; selepas simpan, seksyen dimuat semula dengan had baharu.
const limitOpen = ref(false);
const limitForm = useForm({ max_total: '' as string | number, remark: '' });

function openLimitDialog(): void {
    limitForm.reset();
    limitForm.clearErrors();
    limitForm.max_total = data.value?.max_total ?? '';
    limitOpen.value = true;
}

function submitLimit(): void {
    limitForm.post('/home/closing-wac/limit', {
        preserveScroll: true,
        only: ['closingWac', 'flash', 'errors'],
        onSuccess: () => {
            limitOpen.value = false;
        },
    });
}

watch(limitOpen, (isOpen) => {
    if (!isOpen) {
        limitForm.clearErrors();
    }
});

const current = computed<View | null>(() => data.value?.views?.[mode.value] ?? null);
const over = computed(() => (current.value?.over_limit_by ?? 0) > 0);

const million = (value: number): string => `RM${(value / 1_000_000).toLocaleString('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} j`;
const rm = (value: number): string => `RM${value.toLocaleString('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
const grams = (value: number): string => value.toLocaleString('en-MY', { maximumFractionDigits: 0 });
const grams2 = (value: number): string => value.toLocaleString('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

// Bar had: skala = nilai yang lebih besar antara jumlah dan had; penanda had berdiri pada kedudukannya; bahagian melebihi had berwarna merah.
const scale = computed(() => Math.max(current.value?.total_closing ?? 0, data.value?.max_total ?? 0, 1));
const capPercent = computed(() => ((data.value?.max_total ?? 0) / scale.value) * 100);
const fillPercent = computed(() => (Math.min(current.value?.total_closing ?? 0, data.value?.max_total ?? 0) / scale.value) * 100);
const overPercent = computed(() => over.value ? ((current.value!.total_closing - (data.value?.max_total ?? 0)) / scale.value) * 100 : 0);
const usedPercent = computed(() => ((current.value?.total_closing ?? 0) / Math.max(data.value?.max_total ?? 1, 1)) * 100);

const asOfLabel = computed(() => {
    const raw = data.value?.stock_as_of;

    if (!raw) {
        return null;
    }

    const date = new Date(raw.replace(' ', 'T'));

    return Number.isNaN(date.getTime()) ? raw : date.toLocaleString('ms-MY', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
});

const holderRows = computed(() => (data.value?.holders ?? []).map((h) => ({ holder: h.holder, ...h[mode.value] })));
const holderTotal = computed(() => holderRows.value.reduce((sum, h) => ({ weight: sum.weight + h.weight, cost: sum.cost + h.cost, non_weight: sum.non_weight + h.non_weight }), { weight: 0, cost: 0, non_weight: 0 }));

const monthsTotal = computed(() => (data.value?.pool?.months ?? []).reduce((sum, m) => ({ weight: sum.weight + m.jewellery.weight, cost: sum.cost + m.jewellery.cost }), { weight: 0, cost: 0 }));
const BADGE = 'rounded px-2 py-0.5 text-[11px] font-medium';

// Carta 1 - nilai ikut holder (RM juta), bar bertindan: WAC (berat holder x harga purata) + Non-weight; holder terbesar dahulu.
const round2 = (value: number): number => Math.round(value * 100) / 100;
const holderChart = computed(() =>
    holderRows.value
        .map((h) => ({ label: h.holder, wac: round2((h.weight * (current.value?.average_price ?? 0)) / 1_000_000), non_weight: round2(h.non_weight / 1_000_000) }))
        .sort((a, b) => b.wac + b.non_weight - (a.wac + a.non_weight)),
);
const HOLDER_SERIES = [
    { key: 'wac', label: 'WAC (RM j)', color: CHART_COLORS.stock },
    { key: 'non_weight', label: 'Non-weight (RM j)', color: CHART_COLORS.sold },
];

// Carta 2 - harga purata WAC mengikut pembelian (RM/g): harga purata kumulatif selepas setiap komponen pool, berbanding harga beli komponen itu sendiri.
const MONTHS_MS = ['Jan', 'Feb', 'Mac', 'Apr', 'Mei', 'Jun', 'Jul', 'Ogo', 'Sep', 'Okt', 'Nov', 'Dis'];
const poolChart = computed(() => {
    const pool = data.value?.pool;

    if (!pool) {
        return [];
    }

    const baseMonth = MONTHS_MS[new Date(pool.base.as_of).getMonth()] ?? '';
    const stages = [
        { label: 'Pembukaan 2025', weight: pool.opening.weight, cost: pool.opening.cost },
        { label: `Jan hingga ${baseMonth}`, weight: pool.base.weight, cost: pool.base.cost },
        ...pool.months.map((m) => ({ label: m.label, weight: m.jewellery.weight, cost: m.jewellery.cost })),
    ];
    let weight = 0;
    let cost = 0;

    return stages.map((stage) => {
        weight += stage.weight;
        cost += stage.cost;

        return { label: stage.label, average: round2(cost / weight), period: stage.weight > 0 ? round2(stage.cost / stage.weight) : 0 };
    });
});
const POOL_SERIES = [
    { key: 'average', label: 'Harga purata kumulatif (RM/g)', color: CHART_COLORS.stock },
    { key: 'period', label: 'Harga beli tempoh itu (RM/g)', color: CHART_COLORS.sold },
];
</script>

<template>
    <section v-if="enabled" id="section-closing-wac" class="flex flex-col gap-3" :style="orderStyle('closing_wac')">
        <BlurFade class="flex items-center gap-3">
            <h2 class="flex items-center gap-2 text-xs font-medium uppercase tracking-[0.18em] text-[var(--h-muted)]">
                <Coins class="size-3.5 text-[var(--h-gold)]" />
                Closing Stok &amp; WAC
            </h2>
            <span v-if="asOfLabel" class="rounded-full bg-[var(--h-fill)] px-2 py-0.5 text-[10px] font-medium text-[var(--h-soft)]">Stok {{ asOfLabel }}</span>
            <span class="h-px flex-1 bg-[var(--h-line)]" />
        </BlurFade>

        <Deferred data="closingWac">
            <template #fallback>
                <div class="flex flex-col gap-4 rounded-lg border border-[var(--h-line)] p-5">
                    <Skeleton class="h-10 w-64 bg-[var(--h-line)]" />
                    <Skeleton class="h-3 w-full bg-[var(--h-line)]" />
                    <div class="grid grid-cols-2 gap-3 lg:grid-cols-5">
                        <Skeleton v-for="n in 5" :key="n" class="h-16 bg-[var(--h-line)]" />
                    </div>
                </div>
            </template>

            <BlurFade v-if="data" :delay="0.05">
                <SpotlightCard class="rounded-lg border border-[var(--h-line)] bg-[var(--h-panel)] p-5">
                    <p v-if="!data.available || !current" class="text-sm text-[var(--h-muted)]">Data closing stok tidak dapat dimuatkan sekarang. Cuba muat semula sebentar lagi.</p>

                    <div v-else class="flex flex-col gap-5">
                        <!-- Pandangan: All Stock (lalai, dipaparkan dahulu) atau Own Stock (tolak consignment) -->
                        <!-- <div class="flex flex-wrap items-center justify-between gap-3">
                            <div role="group" aria-label="Pandangan stok" class="inline-flex overflow-hidden rounded-md border border-[var(--h-line)] text-xs">
                                <button
                                    v-for="option in [{ key: 'all', label: 'All stock' }, { key: 'own', label: 'Own stock' }] as const"
                                    :key="option.key"
                                    type="button"
                                    :aria-pressed="mode === option.key"
                                    :class="cn('px-3 py-1.5 transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-inset focus-visible:ring-[var(--h-gold)]', mode === option.key ? 'bg-[var(--h-sel)] font-medium text-[var(--h-fg)]' : 'text-[var(--h-muted)] hover:bg-[var(--h-hover2)]')"
                                    @click="mode = option.key"
                                >
                                    {{ option.label }}
                                </button>
                            </div>
                            <span class="text-[11px] text-[var(--h-faint)]">{{ mode === 'own' ? 'Tolak consignment (anggaran)' : 'Termasuk consignment' }}</span>
                        </div> -->

                        <!-- Jawapan dahulu: Total Closing berbanding had Total WAC -->
                        <div class="flex flex-col gap-2">
                            <div class="flex flex-wrap items-baseline justify-between gap-2">
                                <div class="flex items-baseline gap-3">
                                    <span class="text-xs text-[var(--h-muted)]">Total closing</span>
                                    <span class="text-3xl font-medium tabular-nums text-[var(--h-fg)]" :title="rm(current.total_closing)">{{ million(current.total_closing) }}</span>
                                </div>
                                <span :class="cn(BADGE, 'text-xs', over ? 'bg-[var(--h-bad)]/20 text-[var(--h-bad)]' : 'bg-[var(--h-good)]/20 text-[var(--h-good)]')">
                                    {{ over ? `Melebihi had ${million(current.over_limit_by)}` : `Ruang bawah had ${million(Math.abs(current.over_limit_by))}` }}
                                </span>
                            </div>
                            <div class="relative h-2.5 rounded-full bg-[var(--h-line)]" role="img" :aria-label="`Total closing ${usedPercent.toFixed(0)}% daripada had ${million(data.max_total ?? 0)}`">
                                <div class="absolute inset-y-0 left-0 rounded-l-full bg-[var(--h-gold2)]" :class="!over && 'rounded-r-full'" :style="{ width: fillPercent + '%' }" />
                                <div v-if="over" class="absolute inset-y-0 rounded-r-full bg-[var(--h-bad)]" :style="{ left: capPercent + '%', width: overPercent + '%' }" />
                                <div class="absolute -top-1 h-4.5 w-0.5 bg-[var(--h-fg)]" :style="{ left: capPercent + '%' }" title="Had Total WAC" />
                            </div>
                            <div class="flex justify-between text-[11px] text-[var(--h-muted)]">
                                <span>RM0</span>
                                <span class="inline-flex items-center gap-1.5">
                                    Had {{ million(data.max_total ?? 0) }} (maksimum)
                                    <button
                                        type="button"
                                        class="inline-flex items-center gap-1 rounded px-1.5 py-0.5 text-[var(--h-soft)] transition-colors hover:bg-[var(--h-hover2)] hover:text-[var(--h-fg)] focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-[var(--h-gold)]"
                                        @click="openLimitDialog"
                                    >
                                        <Pencil class="size-3" />
                                        Ubah had
                                    </button>
                                </span>
                                <span class="tabular-nums">{{ usedPercent.toFixed(0) }}% daripada had</span>
                            </div>
                        </div>

                        <!-- Lima kad: berat, harga purata, WAC, Non-Weight, WAC + Non-Weight (= Total closing) -->
                        <div class="grid grid-cols-2 gap-3 lg:grid-cols-5">
                            <div class="flex flex-col gap-0.5 rounded-md bg-[var(--h-fill)] p-3">
                                <span class="text-[11px] text-[var(--h-muted)]">Berat stok</span>
                                <span class="text-lg font-medium tabular-nums text-[var(--h-fg)]">{{ grams(current.weight) }} g</span>
                                <span class="text-[11px] text-[var(--h-faint)]">{{ mode === 'own' ? `tolak consignment ${grams(data.flags?.consignment_weight ?? 0)} g` : 'semua stok' }}</span>
                            </div>
                            <div class="flex flex-col gap-0.5 rounded-md bg-[var(--h-fill)] p-3">
                                <span class="text-[11px] text-[var(--h-muted)]">Harga purata WAC</span>
                                <span class="text-lg font-medium tabular-nums text-[var(--h-fg)]">RM{{ current.average_price.toFixed(2) }}/g</span>
                                <span class="text-[11px] text-[var(--h-faint)]">pool {{ grams(data.pool?.total.weight ?? 0) }} g</span>
                            </div>
                            <div class="flex flex-col gap-0.5 rounded-md bg-[var(--h-fill)] p-3">
                                <span class="text-[11px] text-[var(--h-muted)]">WAC</span>
                                <span class="text-lg font-medium tabular-nums text-[var(--h-fg)]" :title="rm(current.wac)">{{ million(current.wac) }}</span>
                                <span class="text-[11px] text-[var(--h-faint)]">berat x harga purata</span>
                            </div>
                            <div class="flex flex-col gap-0.5 rounded-md bg-[var(--h-fill)] p-3">
                                <span class="text-[11px] text-[var(--h-muted)]">Non-weight</span>
                                <span class="text-lg font-medium tabular-nums text-[var(--h-fg)]" :title="rm(current.non_weight)">{{ million(current.non_weight) }}</span>
                                <span class="text-[11px] text-[var(--h-faint)]">C9, PCG, SILBAR</span>
                            </div>
                            <div class="col-span-2 flex flex-col gap-0.5 rounded-md border border-[var(--h-gold2)]/40 bg-[var(--h-fill)] p-3 lg:col-span-1">
                                <span class="text-[11px] text-[var(--h-muted)]">WAC + Non-weight</span>
                                <span class="text-lg font-medium tabular-nums text-[var(--h-fg)]" :title="rm(current.total_closing)">{{ million(current.total_closing) }}</span>
                                <span class="text-[11px] text-[var(--h-faint)]">Total closing</span>
                            </div>
                        </div>

                        <!-- Used gold: angka Daily Report terakhir dari m9Ecom; maklumat sahaja, tidak masuk Total closing / WAC -->
                        <div v-if="data.used_gold" class="flex flex-col gap-1.5">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <h3 class="text-xs font-medium text-[var(--h-muted)]">Used gold available <span class="font-normal text-[var(--h-faint)]">(tidak termasuk dalam Total closing)</span></h3>
                                <span v-if="data.used_gold.report?.stale" :class="cn(BADGE, 'bg-[var(--h-warn)]/20 text-[var(--h-warn)]')">Laporan lebih sehari</span>
                            </div>
                            <template v-if="data.used_gold.report">
                                <div class="grid grid-cols-2 gap-3">
                                    <div class="flex flex-col gap-0.5 rounded-md bg-[var(--h-fill)] p-3">
                                        <span class="text-[11px] text-[var(--h-muted)]">Gross</span>
                                        <span class="text-lg font-medium tabular-nums text-[var(--h-fg)]">{{ grams2(data.used_gold.report.gross) }} g</span>
                                        <span class="text-[11px] text-[var(--h-faint)]">berat, selepas tolak KIV</span>
                                    </div>
                                    <div class="flex flex-col gap-0.5 rounded-md bg-[var(--h-fill)] p-3">
                                        <span class="text-[11px] text-[var(--h-muted)]">Net</span>
                                        <span class="text-lg font-medium tabular-nums text-[var(--h-fg)]">{{ grams2(data.used_gold.report.net) }} g</span>
                                        <span class="text-[11px] text-[var(--h-faint)]">berat tulen, selepas tolak KIV</span>
                                    </div>
                                </div>
                                <p class="text-[11px] text-[var(--h-faint)]">Daily Report {{ data.used_gold.report.exported_at }} oleh {{ data.used_gold.report.exported_by }}.</p>
                            </template>
                            <p v-else class="rounded-md bg-[var(--h-fill)] p-3 text-xs text-[var(--h-muted)]">
                                {{ data.used_gold.available ? 'Belum ada laporan. Eksport Daily Report di m9Ecom untuk memaparkannya.' : 'Data used gold tidak tersedia sekarang.' }}
                            </p>
                        </div>

                        <!-- Tindakan: berapa gram untuk mencapai had, dan beza vs kos buku -->
                        <div class="flex flex-wrap items-center justify-between gap-x-6 gap-y-2 rounded-md border border-[var(--h-line)] px-3 py-2.5 text-sm">
                            <p class="text-[var(--h-soft)]">
                                Berat maksimum pada had <span class="font-medium tabular-nums text-[var(--h-fg)]">{{ grams(current.max_stock_weight) }} g</span>
                                <template v-if="current.reduce_by_g > 0"> · perlu kurang <span class="font-medium tabular-nums text-[var(--h-bad)]">{{ grams(current.reduce_by_g) }} g</span></template>
                                <template v-else> · ruang tambah <span class="font-medium tabular-nums text-[var(--h-good)]">{{ grams(current.max_stock_weight - current.weight) }} g</span></template>
                            </p>
                            <p class="text-[var(--h-soft)]" :title="`Total closing ${rm(current.total_closing)} tolak kos buku ${rm(current.book_cost)}`">
                                Difference vs kos buku <span class="font-medium tabular-nums text-[var(--h-fg)]">{{ million(current.difference) }}</span>
                            </p>
                        </div>

                        <!-- Mengikut holder: jadual + carta nilai ikut holder -->
                        <div class="grid gap-5 lg:grid-cols-[minmax(0,1.25fr)_minmax(0,1fr)]">
                        <div class="flex flex-col gap-1.5">
                            <h3 class="text-xs font-medium text-[var(--h-muted)]">Mengikut holder</h3>
                            <div class="overflow-x-auto">
                                <table class="w-full min-w-[28rem] text-sm">
                                    <thead>
                                        <tr class="text-right text-[11px] text-[var(--h-muted)]">
                                            <th class="py-1 text-left font-normal">Holder</th>
                                            <th class="py-1 font-normal">Berat (g)</th>
                                            <th class="py-1 font-normal">Kos (RM)</th>
                                            <th class="py-1 font-normal">Non-weight (RM)</th>
                                        </tr>
                                    </thead>
                                    <tbody class="tabular-nums">
                                        <tr v-for="row in holderRows" :key="row.holder" class="border-t border-[var(--h-line)] text-right text-[var(--h-soft)]">
                                            <td class="py-1.5 text-left font-medium text-[var(--h-fg)]">{{ row.holder }}</td>
                                            <td>{{ grams2(row.weight) }}</td>
                                            <td>{{ rm(row.cost).replace('RM', '') }}</td>
                                            <td>{{ rm(row.non_weight).replace('RM', '') }}</td>
                                        </tr>
                                        <tr class="border-t border-[var(--h-line-strong,var(--h-line))] text-right font-medium text-[var(--h-fg)]">
                                            <td class="py-1.5 text-left">Jumlah</td>
                                            <td>{{ grams2(holderTotal.weight) }}</td>
                                            <td>{{ rm(holderTotal.cost).replace('RM', '') }}</td>
                                            <td>{{ rm(holderTotal.non_weight).replace('RM', '') }}</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                            <p class="text-[11px] text-[var(--h-faint)]">
                                Cawangan: berat tolak SILBAR (kos kekal). HQ: tolak BAR dan SPL (berat dan kos). SECURITY diabaikan. Stok dalam transit dikira di cawangan penghantar.
                            </p>
                        </div>

                        <div class="flex flex-col gap-1.5">
                            <h3 class="text-xs font-medium text-[var(--h-muted)]">Nilai ikut holder (RM juta)</h3>
                            <BarsChart :data="holderChart" x-key="label" :series="HOLDER_SERIES" stacked :height="240" />
                            <p class="text-[11px] text-[var(--h-faint)]">WAC = berat holder x harga purata RM{{ current.average_price.toFixed(2) }}/g. Non-weight di atasnya.</p>
                        </div>
                        </div>

                        <!-- Kejujuran data + pecahan pool -->
                        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-[var(--h-line)] pt-3">
                            <div class="flex flex-wrap gap-2">
                                <span v-if="data.flags?.consignment_estimate" :class="cn(BADGE, 'bg-[var(--h-warn)]/20 text-[var(--h-warn)]')" title="Nilai dianggar, bukan daripada JEMiSys">
                                    Consignment: anggaran
                                </span>
                                <span v-else :class="cn(BADGE, 'bg-[var(--h-good)]/20 text-[var(--h-good)]')" title="Piece berjenis invois pembelian consignment di JEMiSys (stok semasa)">
                                    Consignment: JEMiSys, {{ grams(data.flags?.consignment_weight ?? 0) }} g
                                </span>
                                <span v-if="data.flags?.purchase_available" :class="cn(BADGE, 'bg-[var(--h-good)]/20 text-[var(--h-good)]')">
                                    Purchase: JEMiSys, {{ data.flags.purchase_jobsheets }} jobsheet sejak {{ data.flags.purchase_base_as_of }}
                                </span>
                                <span v-else :class="cn(BADGE, 'bg-[var(--h-warn)]/20 text-[var(--h-warn)]')">Purchase JEMiSys tidak tersedia: pool hanya hingga {{ data.flags?.purchase_base_as_of }}</span>
                            </div>
                            <Button type="button" variant="outline" size="sm" class="bg-card" @click="poolOpen = true">Pecahan pool WAC</Button>
                        </div>
                    </div>
                </SpotlightCard>
            </BlurFade>
        </Deferred>

        <!-- Ubah had maksimum Total WAC -->
        <Dialog v-if="data?.available" v-model:open="limitOpen">
            <DialogContent class="sm:max-w-md">
                <form class="flex flex-col gap-4" @submit.prevent="submitLimit">
                    <DialogHeader>
                        <DialogTitle>Ubah had maksimum Total WAC</DialogTitle>
                        <DialogDescription>Bar had, berat maksimum dan kekurangan dikira semula dengan had baharu. Perubahan direkod bersama catatan.</DialogDescription>
                    </DialogHeader>

                    <div class="flex flex-col gap-1.5">
                        <Label for="wac_max_total">Had maksimum (RM)</Label>
                        <Input id="wac_max_total" v-model="limitForm.max_total" type="number" min="1" step="0.01" inputmode="decimal" required />
                        <p v-if="Number(limitForm.max_total) > 0" class="text-xs text-muted-foreground">{{ million(Number(limitForm.max_total)) }}</p>
                        <p v-if="limitForm.errors.max_total" class="text-xs text-destructive">{{ limitForm.errors.max_total }}</p>
                    </div>

                    <div class="flex flex-col gap-1.5">
                        <Label for="wac_limit_remark">Catatan <span class="text-destructive">*</span></Label>
                        <textarea
                            id="wac_limit_remark"
                            v-model="limitForm.remark"
                            rows="3"
                            maxlength="500"
                            required
                            placeholder="Sebab had diubah (wajib)"
                            class="border-input bg-transparent dark:bg-input/30 min-h-16 w-full rounded-md border px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-ring/50 focus-visible:ring-3"
                        />
                        <p v-if="limitForm.errors.remark" class="text-xs text-destructive">{{ limitForm.errors.remark }}</p>
                    </div>

                    <div v-if="data.limit_history?.length" class="flex flex-col gap-1">
                        <h4 class="text-xs font-medium text-muted-foreground">Perubahan terkini</h4>
                        <ul class="flex max-h-32 flex-col gap-1 overflow-y-auto text-xs">
                            <li v-for="(h, index) in data.limit_history" :key="index" class="rounded bg-muted/40 px-2 py-1">
                                <span class="tabular-nums">{{ h.old === null ? '-' : million(h.old) }} → {{ million(h.new) }}</span>
                                <span class="text-muted-foreground"> · {{ h.by ?? '-' }} · {{ h.at }}</span>
                                <span class="block text-muted-foreground">{{ h.remark }}</span>
                            </li>
                        </ul>
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="outline" @click="limitOpen = false">Batal</Button>
                        <Button type="submit" :disabled="limitForm.processing">{{ limitForm.processing ? 'Menyimpan...' : 'Simpan' }}</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <!-- Pecahan pool WAC: baris yang membentuk harga purata, dan apa yang tidak masuk pool -->
        <Dialog v-if="data?.pool" v-model:open="poolOpen">
            <DialogContent class="sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>Pecahan pool WAC</DialogTitle>
                    <DialogDescription>Harga purata = jumlah RM pool dibahagi jumlah gram pool (RM{{ data.pool.average_price.toFixed(2) }}/g).</DialogDescription>
                </DialogHeader>

                <div class="max-h-[60vh] overflow-y-auto">
                    <h4 class="mb-1 text-xs font-medium text-muted-foreground">Harga purata WAC mengikut pembelian (RM/g)</h4>
                    <LinesChart :data="poolChart" x-key="label" :series="POOL_SERIES" :height="200" />
                    <p class="mb-4 mt-1 text-xs text-muted-foreground">Harga purata turun apabila pembelian yang lebih murah masuk pool; pembukaan 2025 paling rendah kerana dibeli pada harga lama.</p>

                    <table class="w-full text-sm">
                        <thead class="text-right text-xs text-muted-foreground">
                            <tr>
                                <th class="py-1 text-left font-normal">Komponen</th>
                                <th class="py-1 font-normal">Berat (g)</th>
                                <th class="py-1 font-normal">RM</th>
                                <th class="py-1 font-normal">RM/g</th>
                            </tr>
                        </thead>
                        <tbody class="tabular-nums">
                            <tr class="border-t border-border text-right">
                                <td class="py-1.5 text-left">Pembukaan 2025</td>
                                <td>{{ grams2(data.pool.opening.weight) }}</td>
                                <td>{{ rm(data.pool.opening.cost).replace('RM', '') }}</td>
                                <td>{{ (data.pool.opening.cost / data.pool.opening.weight).toFixed(2) }}</td>
                            </tr>
                            <tr class="border-t border-border text-right">
                                <td class="py-1.5 text-left">Purchase jewellery 2026 hingga {{ data.pool.base.as_of }} <span class="text-xs text-muted-foreground">(finance)</span></td>
                                <td>{{ grams2(data.pool.base.weight) }}</td>
                                <td>{{ rm(data.pool.base.cost).replace('RM', '') }}</td>
                                <td>{{ (data.pool.base.cost / data.pool.base.weight).toFixed(2) }}</td>
                            </tr>
                            <tr v-for="m in data.pool.months" :key="m.label" class="border-t border-border text-right">
                                <td class="py-1.5 text-left">Purchase jewellery {{ m.label }} <span class="text-xs text-muted-foreground">({{ m.jewellery.jobsheets }} jobsheet, JEMiSys)</span></td>
                                <td>{{ grams2(m.jewellery.weight) }}</td>
                                <td>{{ rm(m.jewellery.cost).replace('RM', '') }}</td>
                                <td>{{ m.jewellery.weight > 0 ? (m.jewellery.cost / m.jewellery.weight).toFixed(2) : '' }}</td>
                            </tr>
                            <tr class="border-t border-border-strong text-right font-medium">
                                <td class="py-1.5 text-left">Pool</td>
                                <td>{{ grams2(data.pool.total.weight) }}</td>
                                <td>{{ rm(data.pool.total.cost).replace('RM', '') }}</td>
                                <td>{{ data.pool.average_price.toFixed(2) }}</td>
                            </tr>
                        </tbody>
                    </table>

                    <h4 class="mt-4 text-xs font-medium text-muted-foreground">Tidak masuk pool (pembelian selepas {{ data.pool.base.as_of }})</h4>
                    <table class="mt-1 w-full text-sm">
                        <thead class="text-right text-xs text-muted-foreground">
                            <tr>
                                <th class="py-1 text-left font-normal">Bulan</th>
                                <th class="py-1 text-left font-normal">Jenis</th>
                                <th class="py-1 font-normal">Jobsheet</th>
                                <th class="py-1 font-normal">Berat (g)</th>
                                <th class="py-1 font-normal">RM</th>
                            </tr>
                        </thead>
                        <tbody class="tabular-nums">
                            <template v-for="m in data.pool.months" :key="m.label">
                                <tr v-for="row in [{ type: 'Gold Bar', v: m.gold_bar }, { type: 'C9 (tiada berat)', v: m.c9 }, { type: 'Upah sahaja (ditunda)', v: m.labour_only }].filter((r) => r.v.jobsheets > 0)" :key="m.label + row.type" class="border-t border-border text-right">
                                    <td class="py-1.5 text-left">{{ m.label }}</td>
                                    <td class="text-left">{{ row.type }}</td>
                                    <td>{{ row.v.jobsheets }}</td>
                                    <td>{{ grams2(row.v.weight) }}</td>
                                    <td>{{ rm(row.v.cost).replace('RM', '') }}</td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                    <p class="mt-3 text-xs text-muted-foreground">
                        Jewellery bulan-bulan selepas {{ data.pool.base.as_of }} berjumlah {{ grams2(monthsTotal.weight) }} g dan {{ rm(monthsTotal.cost) }}. Gold Bar (Go Capital, Eliz, Abdul Razak) dan C9 tidak masuk pool.
                        Jobsheet upah sahaja (kurang RM100/g, kos emas belum masuk) ditunda sehingga kos emas masuk; berat dan RM kedua-duanya dikeluarkan.
                    </p>
                </div>
            </DialogContent>
        </Dialog>
    </section>
</template>
