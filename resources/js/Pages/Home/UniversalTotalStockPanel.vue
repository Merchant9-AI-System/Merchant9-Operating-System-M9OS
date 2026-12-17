<script setup lang="ts">
import { Deferred, usePage } from '@inertiajs/vue3';
import { Warehouse } from '@lucide/vue';
import { computed, ref } from 'vue';
import BlurFade from '@/components/inspira/BlurFade.vue';
import SpotlightCard from '@/components/inspira/SpotlightCard.vue';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Skeleton } from '@/components/ui/skeleton';
import { useHomeModules } from '@/lib/homeModules';

// Total Stok Semua Branch (universal): stok emas (berat, gram) setiap cawangan dalam skop + barang dalam transit
// (rujuk App\Support\HomeSummary\TotalStockFeed). Skop cawangan ditetapkan pentadbir di halaman "Halaman Home".
interface StockRow {
    store: string;
    weight_g: number;
    pieces: number;
    share: number;
}

interface TransitRow {
    type: 'transfer' | 'loan' | 'loan_return';
    from: string;
    to: string;
    pieces: number;
    weight_g: number;
    oldest_days: number | null;
    stuck: boolean;
}

interface TotalStock {
    scope_label: string;
    total_g: number;
    in_stores_g: number;
    transit_g: number;
    transit_rows: TransitRow[];
    transit_stuck_g: number;
    pieces: number;
    rows: StockRow[];
}

const page = usePage<{ universalTotalStock?: TotalStock | null }>();
const { has, orderStyle } = useHomeModules();
const enabled = computed(() => has('u_total_stock'));
const data = computed(() => page.props.universalTotalStock ?? null);

const grams = (value: number): string => value.toLocaleString('en-MY', { maximumFractionDigits: 0 });
const kilograms = (value: number): string => (value / 1000).toLocaleString('en-MY', { maximumFractionDigits: 2 });
const TYPE_LABEL: Record<TransitRow['type'], string> = { transfer: 'Transfer', loan: 'Pinjaman', loan_return: 'Pulang pinjaman' };
const transitOpen = ref(false);
const movingG = computed(() => Math.max(0, (data.value?.transit_g ?? 0) - (data.value?.transit_stuck_g ?? 0)));
const widest = computed(() => Math.max(...(data.value?.rows.map((row) => row.weight_g) ?? [0]), 1));
</script>

<template>
    <section v-if="enabled" id="section-u-total-stock" class="flex flex-col gap-3" :style="orderStyle('u_total_stock')">
        <BlurFade class="flex items-center gap-3">
            <h2 class="flex items-center gap-2 text-xs font-medium uppercase tracking-[0.18em] text-[var(--h-muted)]">
                <Warehouse class="size-3.5 text-[var(--h-gold)]" />
                Total Stok Semua Branch
            </h2>
            <span v-if="data" class="rounded-full bg-[var(--h-fill)] px-2 py-0.5 text-[10px] font-medium text-[var(--h-soft)]">{{ data.scope_label }}</span>
            <span class="h-px flex-1 bg-[var(--h-line)]" />
        </BlurFade>

        <Deferred data="universalTotalStock">
            <template #fallback>
                <div class="flex flex-col gap-4 rounded-lg border border-[var(--h-line)] p-5">
                    <Skeleton class="h-10 w-56 bg-[var(--h-line)]" />
                    <Skeleton v-for="n in 6" :key="n" class="h-4 w-full bg-[var(--h-line)]" />
                </div>
            </template>

            <BlurFade v-if="data" :delay="0.05">
                <SpotlightCard class="rounded-lg border border-[var(--h-line)] bg-[var(--h-panel)] p-5">
                    <!-- SpotlightCard membungkus slot dalam satu div sendiri, jadi grid mesti berada DI DALAMNYA. -->
                    <div class="grid gap-5 lg:grid-cols-[minmax(0,16rem)_1fr]">
                    <div class="flex flex-col gap-3">
                        <span class="text-xs text-[var(--h-muted)]">Jumlah stok emas</span>
                        <div class="flex items-baseline gap-2">
                            <span class="text-3xl font-medium tabular-nums text-[var(--h-fg)]">{{ grams(data.total_g) }}</span>
                            <span class="text-sm text-[var(--h-muted)]">g</span>
                        </div>
                        <p class="text-xs text-[var(--h-muted)]">≈ {{ kilograms(data.total_g) }} kg · {{ data.pieces.toLocaleString('en-MY') }} unit di cawangan</p>

                        <dl class="grid grid-cols-2 gap-x-4 gap-y-2 text-xs">
                            <div class="flex flex-col">
                                <dt class="text-[var(--h-muted)]">Di cawangan</dt>
                                <dd class="tabular-nums text-[var(--h-soft)]">{{ grams(data.in_stores_g) }} g</dd>
                            </div>
                            <div v-if="data.transit_g > 0" class="flex flex-col">
                                <dt class="text-[var(--h-muted)]">Dalam transit</dt>
                                <dd>
                                    <button
                                        v-if="data.transit_rows.length > 0"
                                        type="button"
                                        class="tabular-nums text-[var(--h-soft)] underline decoration-dotted underline-offset-4 hover:text-[var(--h-fg)] focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-[var(--h-gold)]"
                                        @click="transitOpen = true"
                                    >
                                        {{ grams(data.transit_g) }} g
                                    </button>
                                    <span v-else class="tabular-nums text-[var(--h-soft)]">{{ grams(data.transit_g) }} g</span>
                                </dd>
                            </div>
                        </dl>
                        <p class="text-[11px] text-[var(--h-faint)]">Berat emas (GoldWeight) stok sedia ada. Bar emas dikecualikan.</p>
                    </div>

                    <ul class="flex flex-col gap-2.5">
                        <li v-for="row in data.rows" :key="row.store" class="flex flex-col gap-1">
                            <div class="flex items-baseline justify-between gap-3 text-sm">
                                <span class="font-medium text-[var(--h-fg)]">{{ row.store }}</span>
                                <span class="tabular-nums text-[var(--h-soft)]">
                                    {{ grams(row.weight_g) }} g
                                    <span class="text-xs text-[var(--h-muted)]">· {{ row.share }}%</span>
                                </span>
                            </div>
                            <div class="h-1.5 overflow-hidden rounded-full bg-[var(--h-line)]">
                                <div class="h-full rounded-full bg-[var(--h-gold2)] transition-[width] duration-700" :style="{ width: (row.weight_g / widest) * 100 + '%' }" />
                            </div>
                        </li>
                        <li v-if="data.rows.length === 0" class="text-sm text-[var(--h-muted)]">Tiada stok bagi skop ini.</li>
                    </ul>
                    </div>
                </SpotlightCard>
            </BlurFade>
        </Deferred>

        <!-- Butiran barang dalam transit: jenis, laluan, bilangan, berat dan tempoh tertua -->
        <Dialog v-if="data" v-model:open="transitOpen">
            <DialogContent class="sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>Barang dalam transit</DialogTitle>
                    <DialogDescription>
                        {{ grams(data.transit_g) }} g: {{ grams(movingG) }} g sedang dalam perjalanan, {{ grams(data.transit_stuck_g) }} g kemungkinan tersangkut (lebih 30 hari, mungkin transit belum ditutup di JEMiSys).
                    </DialogDescription>
                </DialogHeader>

                <div class="max-h-[60vh] overflow-y-auto rounded-md border border-border">
                    <table class="w-full text-sm">
                        <thead class="sticky top-0 bg-card text-xs text-muted-foreground">
                            <tr class="border-b border-border text-left">
                                <th class="px-3 py-2 font-medium">Laluan</th>
                                <th class="px-3 py-2 font-medium">Jenis</th>
                                <th class="px-3 py-2 text-right font-medium">Unit</th>
                                <th class="px-3 py-2 text-right font-medium">Berat</th>
                                <th class="px-3 py-2 text-right font-medium">Tertua</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in data.transit_rows" :key="`${row.type}|${row.from}|${row.to}`" class="border-b border-border last:border-b-0" :class="row.stuck && 'text-muted-foreground'">
                                <td class="px-3 py-2 font-medium">{{ row.from }} → {{ row.to || '-' }}</td>
                                <td class="px-3 py-2 text-xs">{{ TYPE_LABEL[row.type] }}</td>
                                <td class="px-3 py-2 text-right tabular-nums">{{ row.pieces.toLocaleString('en-MY') }}</td>
                                <td class="px-3 py-2 text-right tabular-nums">{{ grams(row.weight_g) }} g</td>
                                <td class="px-3 py-2 text-right tabular-nums">
                                    <span v-if="row.oldest_days !== null">{{ row.oldest_days.toLocaleString('en-MY') }} hari</span>
                                    <span v-if="row.stuck" class="ml-1.5 rounded bg-amber-500/15 px-1.5 py-0.5 text-[10px] font-medium text-amber-500">Tersangkut?</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p class="text-xs text-muted-foreground">Tertua = hari sejak kemas kini terakhir keping tertua dalam laluan itu (anggaran tempoh dalam transit). Bar emas dikecualikan.</p>
            </DialogContent>
        </Dialog>
    </section>
</template>
