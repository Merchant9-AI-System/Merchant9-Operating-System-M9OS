<script setup lang="ts">
import { Deferred, useForm, usePage } from '@inertiajs/vue3';
import { ClipboardCheck } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import BlurFade from '@/components/inspira/BlurFade.vue';
import ConfettiBurst from '@/components/inspira/ConfettiBurst.vue';
import NumberTicker from '@/components/inspira/NumberTicker.vue';
import SpotlightCard from '@/components/inspira/SpotlightCard.vue';
import { Checkbox } from '@/components/ui/checkbox';
import { Skeleton } from '@/components/ui/skeleton';
import { useHomeModules } from '@/lib/homeModules';
import ChecklistRow from './ChecklistRow.vue';
import type { ChecklistItem } from './types';

// Semakan pagi cawangan (rujuk App\Support\HomeSummary\ChecklistFeed): satu senarai bagi CAWANGAN utk hari ini
// (waktu Malaysia). Setiap item ditanda OK / ada isu (rujuk ChecklistRow). Tertunggak = belum disemak selepas "sebelum".
interface Checklist {
    date: string;
    total: number;
    done: number;
    overdue: number;
    issues: number;
    items: ChecklistItem[];
}

const page = usePage<{ hasBranch?: boolean; checklist?: Checklist | null }>();
const { has, orderStyle } = useHomeModules();
const hasBranch = computed(() => has('checklist'));
const data = computed(() => page.props.checklist ?? null);
const pct = computed(() => (data.value && data.value.total > 0 ? Math.round((data.value.done / data.value.total) * 100) : 0));
const celebrate = ref(false);

// Item yang dipilih melalui kotak tanda - BELUM disimpan sehingga butang Simpan ditekan.
const selected = ref<number[]>([]);
const pendingIds = computed(() => data.value?.items.filter((item) => !item.done).map((item) => item.id) ?? []);
const selectedIds = computed(() => selected.value.filter((id) => pendingIds.value.includes(id)));
const allSelected = computed(() => pendingIds.value.length > 0 && selectedIds.value.length === pendingIds.value.length);
const bulk = useForm<{ items: number[] }>({ items: [] });

function select(id: number, value: boolean): void {
    selected.value = value ? [...selected.value.filter((other) => other !== id), id] : selected.value.filter((other) => other !== id);
}

function saveSelected(): void {
    bulk.items = selectedIds.value;
    bulk.post('/checklist', {
        only: ['checklist', 'flash', 'errors'],
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => (selected.value = []),
    });
}

// Letusan confetti sekali bila item terakhir ditanda (bukan semasa muat halaman dgn semua sudah siap).
watch(
    () => data.value?.done,
    (done, previous) => {
        if (data.value && previous !== undefined && done === data.value.total && data.value.total > 0 && done > previous) {
            celebrate.value = true;
            setTimeout(() => (celebrate.value = false), 1400);
        }
    },
);
</script>

<template>
    <section v-if="hasBranch" id="section-checklist" class="flex flex-col gap-3" :style="orderStyle('checklist')">
        <Deferred data="checklist">
            <template #fallback>
                <div class="flex flex-col gap-3 rounded-lg border border-[var(--h-line)] p-5">
                    <Skeleton class="h-6 w-48 bg-[var(--h-line)]" />
                    <Skeleton v-for="n in 3" :key="n" class="h-10 w-full bg-[var(--h-line)]" />
                </div>
            </template>

            <template v-if="data && data.total > 0">
                <BlurFade class="flex items-center gap-3">
                    <h2 class="flex items-center gap-2 text-xs font-medium uppercase tracking-[0.18em] text-[var(--h-muted)]">
                        <ClipboardCheck class="size-3.5 text-[var(--h-gold)]" />
                        Checklist Harian
                    </h2>
                    <span class="rounded-full bg-[var(--h-gold2)]/25 px-2 py-0.5 text-[10px] font-medium text-[var(--h-gold)]">Hari ini · {{ data.date }}</span>
                    <span
                        v-if="data.overdue > 0"
                        class="rounded-full bg-[var(--h-bad)]/20 px-2 py-0.5 text-[10px] font-medium text-[var(--h-bad)]"
                    >
                        {{ data.overdue }} tertunggak
                    </span>
                    <span v-if="data.issues > 0" class="rounded-full bg-[var(--h-bad)]/20 px-2 py-0.5 text-[10px] font-medium text-[var(--h-bad)]">
                        {{ data.issues }} isu
                    </span>
                    <span class="h-px flex-1 bg-[var(--h-line)]" />
                    <span class="text-xs text-[var(--h-muted)]"><NumberTicker :value="String(data.done)" :duration="500" /> / {{ data.total }}</span>
                </BlurFade>

                <BlurFade :delay="0.05">
                    <SpotlightCard class="flex flex-col gap-3 rounded-lg border border-[var(--h-line)] bg-[var(--h-panel)] p-5">
                        <ConfettiBurst :active="celebrate" />
                        <p v-if="data.done === data.total" class="text-sm font-medium text-[var(--h-good)]">Semua semakan hari ini siap. Syabas!</p>
                        <div class="h-1.5 overflow-hidden rounded-full bg-[var(--h-line)]">
                            <div
                                class="h-full rounded-full transition-[width] duration-700 ease-out"
                                :class="data.done === data.total ? 'bg-[var(--h-good)]' : 'bg-[var(--h-gold2)]'"
                                :style="{ width: pct + '%' }"
                            />
                        </div>

                        <ul class="flex flex-col divide-y divide-[var(--h-line)]">
                            <ChecklistRow
                                v-for="item in data.items"
                                :key="item.id"
                                :item="item"
                                :selected="selectedIds.includes(item.id)"
                                @select="select(item.id, $event)"
                            />
                        </ul>

                        <div v-if="pendingIds.length > 0" class="flex items-center justify-between gap-3 border-t border-[var(--h-line)] pt-3 text-xs">
                            <label class="flex cursor-pointer items-center gap-2 text-[var(--h-muted)]">
                                <Checkbox
                                    :model-value="allSelected ? true : selectedIds.length > 0 ? 'indeterminate' : false"
                                    aria-label="Pilih semua item yang belum disemak"
                                    @update:model-value="selected = allSelected ? [] : [...pendingIds]"
                                />
                                Pilih semua
                            </label>
                            <button
                                type="button"
                                class="rounded-full bg-[var(--h-gold2)] px-4 py-1.5 font-medium text-black disabled:cursor-default disabled:opacity-40"
                                :disabled="selectedIds.length === 0 || bulk.processing"
                                @click="saveSelected"
                            >
                                {{ bulk.processing ? 'Menyimpan…' : selectedIds.length > 0 ? `Simpan ${selectedIds.length} sebagai OK` : 'Simpan' }}
                            </button>
                        </div>
                    </SpotlightCard>
                </BlurFade>
            </template>
        </Deferred>
    </section>
</template>
