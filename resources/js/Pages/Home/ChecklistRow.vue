<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Camera, X } from '@lucide/vue';
import { computed, ref } from 'vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Popover, PopoverAnchor, PopoverContent } from '@/components/ui/popover';
import { Textarea } from '@/components/ui/textarea';
import { readAsDataUrl, shrinkImage } from '@/lib/shrinkImage';
import type { ChecklistItem } from './types';

// Satu item semakan pagi: "OK" atau "Ada isu" (remark wajib), catatan pilihan, dan gambar bagi item yang
// membenarkannya (rujuk ChecklistToggleController).
const props = defineProps<{ item: ChecklistItem; selected: boolean }>();
const emit = defineEmits<{ select: [value: boolean] }>();

const MAX_PHOTOS = 5;

const open = ref(false);
const previews = ref<string[]>([]);
const preparing = ref(false);
const form = useForm<{ done: boolean; status: 'ok' | 'issue'; remark: string; photos: File[]; remove_photos: number[] }>({
    done: true,
    status: 'ok',
    remark: '',
    photos: [],
    remove_photos: [],
});

const isIssue = computed(() => props.item.status === 'issue');
const photoCount = computed(() => props.item.photos.length - form.remove_photos.length + form.photos.length);
const errorText = computed(() => Object.values(form.errors)[0] ?? null);
// Sudah disemak: tanda (OK) atau sengkang (ada isu), berwarna dan tidak boleh diklik. Belum: tanda = dipilih sahaja.
const boxState = computed(() => (props.item.done ? (isIssue.value ? 'indeterminate' : true) : props.selected));
const boxClass = computed(() => [
    'relative mt-0.5 size-5 cursor-pointer after:absolute after:-inset-2.5',
    props.item.done
        ? isIssue.value
            ? 'disabled:opacity-100 data-[state=indeterminate]:border-[var(--h-bad)] data-[state=indeterminate]:bg-[var(--h-bad)]/20 data-[state=indeterminate]:text-[var(--h-bad)]'
            : 'disabled:opacity-100 data-[state=checked]:border-[var(--h-good)] data-[state=checked]:bg-[var(--h-good)]/20 data-[state=checked]:text-[var(--h-good)]'
        : props.item.overdue && !props.selected
          ? 'border-[var(--h-bad)]'
          : '',
]);

/** Kotak tanda hanya MEMILIH (belum disimpan); simpan serentak melalui butang di ChecklistPanel. */
function toggleSelect(): void {
    if (!props.item.done && !open.value && !form.processing) {
        emit('select', !props.selected);
    }
}

/** Ada perubahan belum disimpan - popover tidak ditutup oleh klik di luar / Esc (guna "Tutup"). */
const isDirty = computed(() => form.remark !== (props.item.remark ?? '') || form.photos.length > 0 || form.remove_photos.length > 0);

function onOpenChange(value: boolean): void {
    if (!value && !isDirty.value) {
        close();
    }
}

function edit(status?: 'ok' | 'issue'): void {
    emit('select', false);

    // Borang sudah terbuka: tukar status sahaja supaya remark/gambar yang ditaip tidak hilang.
    if (open.value) {
        form.status = status ?? form.status;

        return;
    }

    previews.value = [];
    form.clearErrors();
    form.done = true;
    form.status = status ?? props.item.status ?? 'ok';
    form.remark = props.item.remark ?? '';
    form.photos = [];
    form.remove_photos = [];
    open.value = true;
    focusRemark();
}

// Popover memfokus butang pertama secara lalai; alihkan ke kotak remark selepas ia siap dipaparkan.
function focusRemark(): void {
    setTimeout(() => document.getElementById(`remark-${props.item.id}`)?.focus(), 60);
}

function close(): void {
    open.value = false;
    previews.value = [];
}

function submit(): void {
    form.post('/checklist/' + props.item.id, {
        only: ['checklist', 'flash', 'errors'],
        preserveScroll: true,
        preserveState: true,
        onSuccess: close,
    });
}

function undo(): void {
    form.done = false;
    submit();
}

async function onPick(event: Event): Promise<void> {
    const input = event.target as HTMLInputElement;
    const files = Array.from(input.files ?? []).slice(0, Math.max(0, MAX_PHOTOS - photoCount.value));
    input.value = '';
    preparing.value = true;

    for (const file of files) {
        const small = await shrinkImage(file);
        form.photos = [...form.photos, small];
        previews.value = [...previews.value, await readAsDataUrl(small)];
    }

    preparing.value = false;
}

function removeNew(index: number): void {
    previews.value = previews.value.filter((_, i) => i !== index);
    form.photos = form.photos.filter((_, i) => i !== index);
}
</script>

<template>
    <li class="flex flex-col gap-2 py-3">
        <div class="flex items-start gap-3">
            <Checkbox
                :model-value="boxState"
                :aria-label="item.title"
                :disabled="item.done || open || form.processing"
                :class="boxClass"
                @update:model-value="(value) => emit('select', value === true)"
            />

            <div class="min-w-0 flex-1">
                <p class="text-sm select-none" :class="item.done ? '' : 'cursor-pointer'" @click="toggleSelect">{{ item.title }}</p>
                <p v-if="item.description" class="text-xs text-[var(--h-muted)]">{{ item.description }}</p>
                <p v-if="item.done" class="text-xs" :class="isIssue ? 'text-[var(--h-bad)]' : 'text-[var(--h-good)]'">
                    {{ isIssue ? 'Ada isu' : 'OK' }} · {{ item.done_at }} · {{ item.done_by }}
                </p>
                <p v-else-if="item.overdue" class="text-xs text-[var(--h-bad)]">Tertunggak · sebelum {{ item.due }}</p>
                <p v-else-if="item.due" class="text-xs text-[var(--h-muted)]">Sebelum {{ item.due }}</p>
                <p v-if="item.remark" class="mt-1 whitespace-pre-line text-xs">{{ item.remark }}</p>
                <div v-if="item.photos.length" class="mt-2 flex flex-wrap gap-2">
                    <a v-for="(url, index) in item.photos" :key="url" :href="url" target="_blank" rel="noopener">
                        <img :src="url" :alt="`${item.title} - gambar ${index + 1}`" loading="lazy" class="size-14 rounded border border-[var(--h-line)] object-cover" />
                    </a>
                </div>
            </div>

            <Popover :open="open" @update:open="onOpenChange">
                <PopoverAnchor as-child>
                    <div class="flex shrink-0 gap-1.5 text-xs">
                        <template v-if="!item.done">
                            <button type="button" class="rounded-full border border-[var(--h-good)]/50 px-3 py-1 text-[var(--h-good)] hover:bg-[var(--h-good)]/15" @click="edit('ok')">OK</button>
                            <button type="button" class="rounded-full border border-[var(--h-bad)]/50 px-3 py-1 text-[var(--h-bad)] hover:bg-[var(--h-bad)]/15" @click="edit('issue')">Ada isu</button>
                        </template>
                        <button v-else type="button" class="rounded-full border border-[var(--h-line)] px-3 py-1 text-[var(--h-muted)] hover:border-[var(--h-gold)]" @click="edit()">Ubah</button>
                    </div>
                </PopoverAnchor>

                <!-- Popover diportal ke luar .home-root: guna warna shadcn, bukan token --h-*. -->
                <PopoverContent
                    align="end"
                    :side-offset="8"
                    :collision-padding="12"
                    class="max-h-(--reka-popover-content-available-height) w-[min(22rem,calc(100vw-1.5rem))] overflow-y-auto"
                >
                    <form class="flex flex-col gap-3" @submit.prevent="submit">
                        <p class="text-sm font-medium">{{ item.title }}</p>

                        <div class="flex gap-1.5 text-xs" role="radiogroup" aria-label="Status">
                            <button
                                type="button"
                                role="radio"
                                :aria-checked="form.status === 'ok'"
                                class="rounded-full border px-3 py-1"
                                :class="form.status === 'ok' ? 'border-emerald-600 bg-emerald-600/15 text-emerald-700 dark:border-emerald-400 dark:text-emerald-400' : 'text-muted-foreground'"
                                @click="form.status = 'ok'"
                            >
                                OK
                            </button>
                            <button
                                type="button"
                                role="radio"
                                :aria-checked="form.status === 'issue'"
                                class="rounded-full border px-3 py-1"
                                :class="form.status === 'issue' ? 'border-red-600 bg-red-600/15 text-red-700 dark:border-red-400 dark:text-red-400' : 'text-muted-foreground'"
                                @click="form.status = 'issue'"
                            >
                                Ada isu
                            </button>
                        </div>

                        <Textarea
                            :id="`remark-${item.id}`"
                            v-model="form.remark"
                            rows="3"
                            maxlength="1000"
                            :required="form.status === 'issue'"
                            :placeholder="form.status === 'issue' ? 'Remark (wajib): apa isunya?' : 'Remark (pilihan)'"
                            :aria-label="`Remark ${item.title}`"
                        />

                        <div v-if="item.allows_photo" class="flex flex-wrap items-center gap-2">
                            <template v-for="(url, index) in item.photos" :key="url">
                                <span v-if="!form.remove_photos.includes(index)" class="relative">
                                    <img :src="url" :alt="`Gambar ${index + 1}`" class="size-16 rounded border object-cover" />
                                    <button type="button" class="absolute -top-1.5 -right-1.5 rounded-full bg-red-600 p-0.5 text-white" aria-label="Buang gambar" @click="form.remove_photos.push(index)">
                                        <X class="size-3" />
                                    </button>
                                </span>
                            </template>
                            <span v-for="(url, index) in previews" :key="index" class="relative">
                                <img :src="url" :alt="`Gambar baharu ${index + 1}`" class="size-16 rounded border border-amber-500 object-cover" />
                                <button type="button" class="absolute -top-1.5 -right-1.5 rounded-full bg-red-600 p-0.5 text-white" aria-label="Buang gambar" @click="removeNew(index)">
                                    <X class="size-3" />
                                </button>
                            </span>
                            <label v-if="photoCount < MAX_PHOTOS" class="flex size-16 cursor-pointer flex-col items-center justify-center gap-1 rounded border border-dashed text-[10px] text-muted-foreground hover:border-amber-500">
                                <Camera class="size-4" />
                                {{ preparing ? 'Sedia…' : 'Gambar' }}
                                <input type="file" accept="image/jpeg,image/png,image/webp" multiple class="sr-only" @change="onPick" />
                            </label>
                        </div>

                        <p v-if="errorText" class="text-xs text-red-600 dark:text-red-400">{{ errorText }}</p>

                        <div class="flex items-center gap-2">
                            <Button type="submit" size="sm" :disabled="form.processing || preparing">{{ form.processing ? 'Menyimpan…' : 'Simpan' }}</Button>
                            <Button type="button" size="sm" variant="ghost" @click="close">Tutup</Button>
                            <Button v-if="item.done" type="button" size="sm" variant="ghost" class="ml-auto text-red-600 dark:text-red-400" :disabled="form.processing" @click="undo">Buang semakan</Button>
                        </div>
                    </form>
                </PopoverContent>
            </Popover>
        </div>

        <p v-if="errorText && !open" class="ml-8 text-xs text-[var(--h-bad)]">{{ errorText }}</p>
    </li>
</template>
