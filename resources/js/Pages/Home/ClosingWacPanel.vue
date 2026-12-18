<script setup lang="ts">
import { Deferred, usePage } from '@inertiajs/vue3';
import { Coins } from '@lucide/vue';
import { computed, ref } from 'vue';
import BlurFade from '@/components/inspira/BlurFade.vue';
import SpotlightCard from '@/components/inspira/SpotlightCard.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Skeleton } from '@/components/ui/skeleton';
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
                    <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                        <Skeleton v-for="n in 4" :key="n" class="h-16 bg-[var(--h-line)]" />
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
                                <span>Had {{ million(data.max_total ?? 0) }} (maksimum)</span>
                                <span class="tabular-nums">{{ usedPercent.toFixed(0) }}% daripada had</span>
                            </div>
                        </div>

                        <!-- Empat kad: berat, harga purata, WAC, Non-Weight -->
                        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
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

                        <!-- Mengikut holder -->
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

        <!-- Pecahan pool WAC: baris yang membentuk harga purata, dan apa yang tidak masuk pool -->
        <Dialog v-if="data?.pool" v-model:open="poolOpen">
            <DialogContent class="sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>Pecahan pool WAC</DialogTitle>
                    <DialogDescription>Harga purata = jumlah RM pool dibahagi jumlah gram pool (RM{{ data.pool.average_price.toFixed(2) }}/g).</DialogDescription>
                </DialogHeader>

                <div class="max-h-[60vh] overflow-y-auto">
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
