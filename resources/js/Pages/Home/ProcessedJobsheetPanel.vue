<script setup lang="ts">
import { Deferred, usePage, usePoll } from '@inertiajs/vue3';
import { ArrowRightLeft, Ban, ClipboardList, PackageCheck, PackagePlus, ShieldOff, Truck } from '@lucide/vue';
import type { Component } from 'vue';
import { computed, onMounted, ref } from 'vue';
import BlurFade from '@/components/inspira/BlurFade.vue';
import SpotlightCard from '@/components/inspira/SpotlightCard.vue';
import ImagePreview from '@/components/ImagePreview.vue';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { useHomeModules } from '@/lib/homeModules';

// Processed Jobsheet (universal): tindakan yang staf buat HARI INI - permintaan stok, transfer (cipta / approve / terima / cancel)
// dan stop suggestion (rujuk App\Support\HomeSummary\ProcessedJobsheetFeed). Skop cawangan ditetapkan pentadbir di "Halaman Home".
type JobType = 'transfer' | 'demand' | 'stop';

interface JobRow {
    id: number;
    type: JobType;
    action: string;
    label: string;
    title: string;
    detail: string;
    by: string;
    store: string;
    mine: boolean;
    time: string;
    code: string;
    image_url: string | null;
    name: string | null;
}

interface Jobsheet {
    scope_label: string;
    date_label: string;
    total: number;
    counts: Record<JobType, number>;
    rows: JobRow[];
}

const INITIAL_ROWS = 10;

const page = usePage<{ universalJobsheet?: Jobsheet | null }>();
const { has, orderStyle } = useHomeModules();
const enabled = computed(() => has('u_jobsheet'));
const data = computed(() => page.props.universalJobsheet ?? null);

// Muat semula senyap setiap 30 saat supaya tindakan staf lain di cawangan terus kelihatan (tindakan sendiri dikemas kini serta-merta
// oleh panel Tindakan Stok). Inertia menjarangkan permintaan bila tab di latar belakang; hanya bermula bila modul dipasang.
const POLL_MS = 30_000;
const { start } = usePoll(POLL_MS, { only: ['universalJobsheet'], showProgress: false }, { autoStart: false });

onMounted(() => {
    if (enabled.value) {
        start();
    }
});

const filter = ref<'all' | JobType>('all');
const mineOnly = ref(false);
const expanded = ref(false);

// Ikon + warna lencana mengikut tindakan (token --h-*; hijau/merah/emas selaras panel Tindakan Stok).
const ACTION_STYLE: Record<string, { icon: Component; tone: string }> = {
    request: { icon: PackagePlus, tone: 'bg-[var(--h-fill)] text-[var(--h-soft)]' },
    create: { icon: ArrowRightLeft, tone: 'bg-[var(--h-fill)] text-[var(--h-soft)]' },
    approve: { icon: Truck, tone: 'bg-sky-500/15 text-sky-500' },
    receive: { icon: PackageCheck, tone: 'bg-emerald-500/15 text-emerald-500' },
    cancel: { icon: Ban, tone: 'bg-rose-500/15 text-rose-500' },
    stop: { icon: ShieldOff, tone: 'bg-amber-500/15 text-amber-500' },
};

// Switch "Saya sahaja" hanya bermakna bila ada tindakan orang lain dalam senarai (jika semua milik sendiri, ia tak mengubah apa-apa).
const hasOthers = computed(() => (data.value?.rows ?? []).some((row) => !row.mine));

const visible = computed(() =>
    (data.value?.rows ?? []).filter((row) => (filter.value === 'all' || row.type === filter.value) && (!mineOnly.value || row.mine)),
);
const shown = computed(() => (expanded.value ? visible.value : visible.value.slice(0, INITIAL_ROWS)));
const hiddenCount = computed(() => Math.max(0, visible.value.length - INITIAL_ROWS));

const tabs = computed(() => {
    const counts = data.value?.counts ?? { transfer: 0, demand: 0, stop: 0 };

    return [
        { value: 'all' as const, title: 'Semua tindakan', count: data.value?.total ?? 0, sub: 'dibuat hari ini' },
        { value: 'demand' as const, title: 'Permintaan stok', count: counts.demand, sub: 'item diminta' },
        { value: 'transfer' as const, title: 'Transfer', count: counts.transfer, sub: 'cipta, approve, terima, cancel' },
        { value: 'stop' as const, title: 'Stop suggestion', count: counts.stop, sub: 'cadangan dihentikan' },
    ];
});

function selectTab(value: 'all' | JobType): void {
    filter.value = value;
    expanded.value = false;
}

const styleOf = (action: string): { icon: Component; tone: string } => ACTION_STYLE[action] ?? ACTION_STYLE.create;
</script>

<template>
    <section v-if="enabled" id="section-u-jobsheet" class="flex flex-col gap-3" :style="orderStyle('u_jobsheet')">
        <BlurFade class="flex items-center gap-3">
            <h2 class="flex items-center gap-2 text-xs font-medium uppercase tracking-[0.18em] text-[var(--h-muted)]">
                <ClipboardList class="size-3.5 text-[var(--h-gold)]" />
                Processed Jobsheet
                <span v-if="data" class="rounded-full bg-[var(--h-fill)] px-2 py-0.5 text-[10px] normal-case tracking-normal text-[var(--h-soft)]">{{ data.scope_label }}</span>
            </h2>
            <span class="h-px flex-1 bg-[var(--h-line)]" />
        </BlurFade>

        <Deferred data="universalJobsheet">
            <template #fallback>
                <div class="flex flex-col gap-3 rounded-lg border border-[var(--h-line)] p-5">
                    <Skeleton class="h-6 w-56 bg-[var(--h-line)]" />
                    <Skeleton v-for="n in 4" :key="n" class="h-12 w-full bg-[var(--h-line)]" />
                </div>
            </template>

            <BlurFade v-if="data" :delay="0.05">
                <SpotlightCard class="flex flex-col gap-5 rounded-lg border border-[var(--h-line)] bg-[var(--h-panel)] p-5">
                    <!-- Empat tab: semua tindakan hari ini, permintaan stok, transfer, stop suggestion -->
                    <div role="tablist" aria-label="Processed Jobsheet" class="grid grid-cols-2 gap-px overflow-hidden rounded-md border border-[var(--h-line)] bg-[var(--h-line)] sm:grid-cols-4">
                        <button
                            v-for="t in tabs"
                            :key="t.value"
                            type="button"
                            role="tab"
                            :aria-selected="filter === t.value"
                            class="relative flex flex-col gap-0.5 p-3 text-left transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-inset focus-visible:ring-[var(--h-gold)]"
                            :class="filter === t.value ? 'bg-[var(--h-sel)]' : 'bg-[var(--h-panel)] hover:bg-[var(--h-hover2)]'"
                            @click="selectTab(t.value)"
                        >
                            <span class="text-xs" :class="filter === t.value ? 'text-[var(--h-fg)]' : 'text-[var(--h-muted)]'">{{ t.title }}</span>
                            <span class="text-xl font-medium tabular-nums" :class="t.count === 0 ? 'text-[var(--h-muted)]' : 'text-[var(--h-gold)]'">{{ t.count }}</span>
                            <span class="text-[11px] text-[var(--h-muted)]">{{ t.sub }}</span>
                            <span v-if="filter === t.value" class="absolute inset-x-0 bottom-0 h-0.5 bg-[var(--h-gold)]" />
                        </button>
                    </div>

                    <div role="tabpanel" class="flex flex-col gap-2">
                        <div class="flex flex-wrap items-center justify-between gap-2 px-1 text-xs text-[var(--h-muted)]">
                            <span>{{ data.date_label }}</span>
                            <label v-if="hasOthers" class="flex cursor-pointer items-center gap-2">
                                <Switch v-model="mineOnly" aria-label="Tunjuk tindakan saya sahaja" />
                                <span>Saya sahaja</span>
                            </label>
                        </div>

                        <p v-if="visible.length === 0" class="rounded-md border border-dashed border-[var(--h-line)] px-4 py-6 text-center text-sm text-[var(--h-muted)]">
                            Tiada tindakan direkodkan hari ini.
                        </p>

                        <div v-else class="flex flex-col rounded-md border border-[var(--h-line)]">
                            <div v-for="row in shown" :key="row.id" class="flex flex-wrap items-center gap-3 border-b border-[var(--h-line)] px-4 py-3 last:border-b-0">
                                <ImagePreview v-if="row.code" :src="row.image_url" :alt="row.code" class="size-10 shrink-0 rounded" />
                                <span v-else class="flex size-10 shrink-0 items-center justify-center rounded" :class="styleOf(row.action).tone">
                                    <component :is="styleOf(row.action).icon" class="size-4" />
                                </span>

                                <div class="min-w-0 flex-1 basis-56">
                                    <div class="flex flex-wrap items-center gap-2 text-sm text-[var(--h-fg)]">
                                        <span class="font-medium">{{ row.code || row.title }}</span>
                                        <span class="rounded px-1.5 py-0.5 text-[10px] font-medium" :class="styleOf(row.action).tone">{{ row.label }}</span>
                                        <span v-if="row.store" class="rounded bg-[var(--h-fill)] px-1.5 py-0.5 text-[10px] font-medium text-[var(--h-soft)]">{{ row.store }}</span>
                                    </div>
                                    <p class="text-xs text-[var(--h-muted)]">
                                        <template v-if="row.detail">{{ row.detail }} · </template>{{ row.name ?? row.title }}
                                    </p>
                                    <p class="text-xs text-[var(--h-faint)]">{{ row.mine ? 'Anda' : row.by }} · {{ row.time }}</p>
                                </div>
                            </div>
                        </div>

                        <button
                            v-if="hiddenCount > 0 || expanded"
                            type="button"
                            class="self-start px-1 text-xs text-[var(--h-muted)] underline-offset-2 hover:underline"
                            @click="expanded = !expanded"
                        >
                            {{ expanded ? 'Tunjuk lebih sedikit' : `Tunjuk semua ${visible.length} tindakan` }}
                        </button>
                    </div>
                </SpotlightCard>
            </BlurFade>
        </Deferred>
    </section>
</template>
