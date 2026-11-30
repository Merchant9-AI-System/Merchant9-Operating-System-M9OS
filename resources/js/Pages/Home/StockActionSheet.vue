<script setup lang="ts">
import { Check, Hash, MessageSquare, Minus, PackagePlus, Plus, Ruler, Scale, Send, ShoppingBag } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import ImagePreview from '@/components/ImagePreview.vue';
import { Button } from '@/components/ui/button';
import { InputGroup, InputGroupAddon, InputGroupButton, InputGroupInput } from '@/components/ui/input-group';
import { Sheet, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle, SheetTrigger } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { Spinner } from '@/components/ui/spinner';
import { Switch } from '@/components/ui/switch';
import { csrfHeaders } from '@/lib/csrf';
import { cn } from '@/lib/utils';

// Sheet tindakan sebuah baris "Cadangan tindakan" di /home. Empat mod (butang bersaiz sama, setiap satu membuka sheet ini dengan modnya):
//  - give    : hantar stok sendiri ke cawangan lain yang kekurangan -> StockTransfer. Pilih piece (saiz + berat tepat) stok sendiri.
//  - request : minta daripada cawangan lain -> StockTransfer. Pilih cawangan asal, kemudian piece (saiz + berat tepat) di sana.
//              Piece yang saiznya HABIS di cawangan ini (tetapi masih laku 3 bulan) ditanda "Padan" dan disusun dahulu.
//  - order   : order ke HQ / Back Office -> SATU baris permintaan bagi SETIAP saiz (kuantiti sendiri). Saiz habis yang masih laku dicadangkan.
//  - demand  : sama dengan order tetapi permintaan biasa (pengguna tanpa kebenaran StockTransfer, atau cadangan "semak dahulu").
// Data piece dimuat bila sheet dibuka (GET /home/stock-action/pieces); borang ialah POST /restock-analysis/{transfer,request}.
type Mode = 'give' | 'request' | 'order' | 'demand';

interface Option {
    store_code: string;
    label: string;
    title: string;
    max: number;
    suggested: number;
}

interface Row {
    code: string;
    store: string;
    name: string | null;
    image_url: string | null;
    verdict: string;
    stock: number;
    target_stock: number;
    gap: number;
    sold_3m: number;
}

interface OwnSize {
    size: string;
    stock: number;
    sold_3m: number;
}

interface FreePiece {
    size: string;
    weight: string;
    stock: number;
}

interface PiecesResponse {
    own_sizes: OwnSize[];
    active_sizes: string[];
    pieces: Record<string, FreePiece[]>;
}

const props = defineProps<{
    mode: Mode;
    row: Row;
    // Cawangan asal (request) / penerima (give); tiada bagi order & demand.
    options?: Option[];
    initialRemark?: string;
}>();

const emit = defineEmits<{ done: [] }>();

const open = ref(false);
const loading = ref(false);
const loadFailed = ref(false);
const submitting = ref(false);
const error = ref<string | null>(null);
const data = ref<PiecesResponse | null>(null);

const isTransfer = computed(() => props.mode === 'give' || props.mode === 'request');
const isRequestMode = computed(() => props.mode === 'request');

const BUTTON: Record<Mode, { label: string; title: string; submit: string }> = {
    give: { label: 'Transfer', title: 'Hantar ke cawangan lain', submit: 'Cipta transfer' },
    request: { label: 'Request', title: 'Minta daripada cawangan lain', submit: 'Hantar request' },
    order: { label: 'Order', title: 'Order ke HQ', submit: 'Hantar order' },
    demand: { label: 'Request', title: 'Hantar permintaan', submit: 'Hantar permintaan' },
};

// --- Keadaan borang ---
const choice = ref('');
const selectedPieces = ref<Record<string, number>>({});
const selectedSizes = ref<Record<string, number>>({});
const extraSize = ref('');
const qty = ref('1');
const weight = ref('');
const remark = ref(props.initialRemark ?? '');
const critical = ref(false);

function reset(): void {
    choice.value = '';
    selectedPieces.value = {};
    selectedSizes.value = {};
    extraSize.value = '';
    qty.value = '1';
    weight.value = '';
    remark.value = props.initialRemark ?? '';
    critical.value = false;
    error.value = null;
}

// Cawangan yang dipilih secara lalai: yang terbaik (pertama dalam senarai).
function preselect(): void {
    if (isTransfer.value && props.options && props.options.length > 0) {
        choice.value = props.options[0].store_code;
    }
}

const chosen = computed(() => props.options?.find((o) => o.store_code === choice.value) ?? null);

// Cawangan yang piece bebasnya dipaparkan: asal (request) atau cawangan sendiri (give).
const pieceStore = computed(() => (isRequestMode.value ? choice.value : props.mode === 'give' ? props.row.store : ''));
const pieceList = computed<FreePiece[]>(() => (pieceStore.value ? (data.value?.pieces[pieceStore.value.toUpperCase()] ?? []) : []));

// Saiz yang HABIS di cawangan ini tetapi masih laku dalam 3 bulan: calon Order dan "padan" bagi Request.
const soldOutSizes = computed(() => (data.value?.own_sizes ?? []).filter((s) => s.stock === 0 && s.sold_3m > 0));
const soldOutKeys = computed(() => new Set(soldOutSizes.value.map((s) => s.size.toLowerCase())));
const activeKeys = computed(() => new Set((data.value?.active_sizes ?? []).map((s) => s.toLowerCase())));

// Request: piece yang padan dahulu.
const sortedPieces = computed(() => [...pieceList.value].sort((a, b) => Number(isMatch(b)) - Number(isMatch(a))));

function isMatch(piece: FreePiece): boolean {
    return isRequestMode.value && soldOutKeys.value.has(piece.size.toLowerCase());
}

const pieceKey = (piece: FreePiece) => `${piece.size}|${piece.weight}`;
const weightText = (value: string) => (value === '' ? '' : `${value}g`);

// --- Pilihan piece (request / give) ---
const pieceTotal = computed(() => Object.values(selectedPieces.value).reduce((sum, n) => sum + n, 0));
const maxQty = computed(() => Math.max(1, chosen.value?.max ?? 1));
const atCap = computed(() => pieceTotal.value >= maxQty.value);

function togglePiece(piece: FreePiece): void {
    const key = pieceKey(piece);
    const next = { ...selectedPieces.value };

    if (key in next) {
        delete next[key];
    } else if (!atCap.value) {
        next[key] = 1;
    }

    selectedPieces.value = next;
}

function stepPiece(piece: FreePiece, delta: number): void {
    const key = pieceKey(piece);
    const current = selectedPieces.value[key] ?? 0;
    const target = current + delta;

    if (target < 1) {
        togglePiece(piece);

        return;
    }

    if (target > piece.stock || (delta > 0 && atCap.value)) {
        return;
    }

    selectedPieces.value = { ...selectedPieces.value, [key]: target };
}

function pickOption(option: Option): void {
    if (choice.value !== option.store_code) {
        choice.value = option.store_code;
        selectedPieces.value = {};
        qty.value = String(Math.min(option.max, Math.max(1, option.suggested)));
    }
}

// --- Pilihan saiz (order / demand): satu baris setiap saiz ---
// Saiz dipilih mengikut nombor menaik (kunci objek berangka disusun JS sendiri, jadi disusun semula di sini).
const sizeEntries = computed<[string, number][]>(() =>
    Object.entries(selectedSizes.value).sort(([a], [b]) => (Number.isNaN(Number(a)) ? Infinity : Number(a)) - (Number.isNaN(Number(b)) ? Infinity : Number(b)) || a.localeCompare(b)),
);
const sizeTotal = computed(() => Object.values(selectedSizes.value).reduce((sum, n) => sum + n, 0));

function toggleSize(size: string): void {
    const next = { ...selectedSizes.value };

    if (size in next) {
        delete next[size];
    } else {
        next[size] = 1;
    }

    selectedSizes.value = next;
}

function setSizeQty(size: string, value: number): void {
    selectedSizes.value = { ...selectedSizes.value, [size]: Math.min(1000, Math.max(1, Math.trunc(value) || 1)) };
}

function addExtraSizes(): void {
    const next = { ...selectedSizes.value };

    for (const raw of extraSize.value.split(/[,;]+/)) {
        const size = raw.trim();

        if (size !== '' && !activeKeys.value.has(size.toLowerCase())) {
            next[size] = next[size] ?? 1;
        }
    }

    selectedSizes.value = next;
    extraSize.value = '';
}

// --- Ringkasan & kesahihan ---
const summary = computed(() => {
    const where = props.row.store;

    if (isTransfer.value) {
        const parts = Object.entries(selectedPieces.value).map(([key, n]) => `${key.split('|')[0]}${key.split('|')[1] ? ` (${key.split('|')[1]}g)` : ''}${n > 1 ? ` x${n}` : ''}`);
        const total = pieceTotal.value > 0 ? pieceTotal.value : Number(qty.value) || 0;
        const detail = parts.length > 0 ? `: sz ${parts.join(', ')}` : '';

        return isRequestMode.value
            ? `Minta ${total} pcs${detail} daripada ${choice.value || '?'} ke ${where}`
            : `Hantar ${total} pcs${detail} daripada ${where} ke ${choice.value || '?'}`;
    }

    const sizes = sizeEntries.value;

    return sizes.length > 0
        ? `${props.mode === 'order' ? 'Order' : 'Minta'} ${sizeTotal.value} pcs: ${sizes.map(([s, n]) => `sz ${s}${n > 1 ? ` x${n}` : ''}`).join(', ')} untuk ${where}`
        : `${props.mode === 'order' ? 'Order' : 'Minta'} ${Number(qty.value) || 0} pcs tanpa saiz untuk ${where}`;
});

const canSubmit = computed(() => {
    if (submitting.value || loading.value) {
        return false;
    }

    if (isTransfer.value) {
        return choice.value !== '' && (pieceTotal.value > 0 || (Number(qty.value) >= 1 && Number(qty.value) <= maxQty.value));
    }

    return Object.keys(selectedSizes.value).length > 0 || Number(qty.value) >= 1;
});

// --- Muat data piece bila sheet dibuka ---
async function load(): Promise<void> {
    loading.value = true;
    loadFailed.value = false;

    const params = new URLSearchParams({ code: props.row.code, store: props.row.store });

    if (isRequestMode.value) {
        (props.options ?? []).forEach((o) => params.append('stores[]', o.store_code));
    } else if (props.mode === 'give') {
        params.append('stores[]', props.row.store);
    }

    try {
        const response = await fetch(`/home/stock-action/pieces?${params.toString()}`, { credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });

        if (!response.ok) {
            throw new Error('load');
        }

        data.value = (await response.json()) as PiecesResponse;
    } catch {
        loadFailed.value = true;
        data.value = null;
    } finally {
        loading.value = false;
    }
}

watch(open, (isOpen) => {
    if (isOpen) {
        reset();
        preselect();
        void load();
    }
});

// --- Hantar ---
async function post(url: string, body: Record<string, unknown>): Promise<{ ok: boolean; data: { message?: string } | null; status: number }> {
    const response = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...csrfHeaders() },
        body: JSON.stringify(body),
    });

    return { ok: response.ok, status: response.status, data: response.headers.get('content-type')?.includes('json') ? await response.json() : null };
}

async function submit(): Promise<void> {
    if (!canSubmit.value) {
        return;
    }

    submitting.value = true;
    error.value = null;

    try {
        const pieces = Object.entries(selectedPieces.value).map(([key, n]) => {
            const [size, w] = key.split('|');

            return { size, weight: w, qty: n };
        });

        const result = isTransfer.value
            ? await post('/restock-analysis/transfer', {
                  code: props.row.code,
                  direction: props.mode,
                  from_store: isRequestMode.value ? choice.value : props.row.store,
                  to_store: isRequestMode.value ? props.row.store : choice.value,
                  ...(pieces.length > 0 ? { pieces } : { qty: Number(qty.value) }),
                  notes: remark.value,
              })
            : await post('/restock-analysis/request', {
                  code: props.row.code,
                  store_code: props.row.store,
                  type: props.mode === 'order' ? 'order' : 'request',
                  is_critical: critical.value,
                  remark: remark.value,
                  lines:
                      Object.keys(selectedSizes.value).length > 0
                          ? Object.entries(selectedSizes.value).map(([size, n]) => ({ size, weight: weight.value, qty: n }))
                          : [{ size: '', weight: weight.value, qty: Number(qty.value) }],
              });

        if (!result.ok) {
            error.value = result.data?.message ?? (result.status === 403 ? 'Anda tidak dibenarkan melakukan tindakan ini.' : 'Tidak dapat dihantar. Cuba lagi.');

            return;
        }

        toast.success(result.data?.message ?? 'Berjaya dihantar.');
        open.value = false;
        emit('done');
    } catch {
        error.value = 'Tidak dapat dihantar. Semak sambungan dan cuba lagi.';
    } finally {
        submitting.value = false;
    }
}

const CHIP = 'inline-flex items-center gap-1.5 rounded-md border bg-card px-2 py-1 text-xs font-medium transition-colors hover:bg-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:pointer-events-none disabled:opacity-50';
const CHIP_ON = 'border-primary bg-primary/10';
</script>

<template>
    <Sheet v-model:open="open">
        <SheetTrigger as-child>
            <Button type="button" size="xs">
                <Send v-if="mode === 'give'" />
                <ShoppingBag v-else-if="mode === 'order'" />
                <PackagePlus v-else />
                {{ BUTTON[mode].label }}
            </Button>
        </SheetTrigger>

        <SheetContent side="right" class="w-full gap-0 p-0 sm:max-w-md">
            <SheetHeader class="gap-3 border-b p-4">
                <div class="flex items-center gap-3">
                    <ImagePreview :src="row.image_url" :alt="row.code" class="size-14 shrink-0 rounded" />
                    <div class="min-w-0">
                        <SheetTitle class="text-base">{{ BUTTON[mode].title }}</SheetTitle>
                        <SheetDescription class="text-xs leading-snug">
                            <span class="font-medium text-foreground">{{ row.code }}</span> · {{ row.store }}<template v-if="row.name"> · {{ row.name }}</template>
                            <br />
                            Stok {{ row.stock }} / disyorkan {{ row.target_stock }}<template v-if="row.gap > 0"> · kurang {{ row.gap }}</template> · terjual {{ row.sold_3m }} dalam 3 bulan
                        </SheetDescription>
                    </div>
                </div>
            </SheetHeader>

            <div class="flex min-h-0 flex-1 flex-col gap-4 overflow-y-auto p-4">
                <!-- Cawangan asal / penerima -->
                <section v-if="isTransfer" class="flex flex-col gap-2">
                    <h3 class="text-xs font-medium text-muted-foreground">{{ isRequestMode ? 'Daripada cawangan' : 'Ke cawangan' }}</h3>
                    <div class="grid grid-cols-2 gap-2">
                        <button
                            v-for="o in options"
                            :key="o.store_code"
                            type="button"
                            :class="cn('flex flex-col items-start rounded-md border bg-card p-2 text-left transition-colors hover:bg-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring', choice === o.store_code && CHIP_ON)"
                            :title="o.title"
                            @click="pickOption(o)"
                        >
                            <span class="flex w-full items-center justify-between text-sm font-medium">
                                {{ o.store_code }}
                                <Check v-if="choice === o.store_code" class="size-3.5 text-primary" />
                            </span>
                            <span class="text-xs text-muted-foreground">{{ o.label }}</span>
                        </button>
                    </div>
                </section>

                <!-- Piece (saiz + berat tepat): request / give -->
                <section v-if="isTransfer" class="flex flex-col gap-2">
                    <div class="flex items-baseline justify-between">
                        <h3 class="text-xs font-medium text-muted-foreground">{{ isRequestMode ? `Piece di ${choice || '...'}` : `Piece stok ${row.store}` }}</h3>
                        <span v-if="chosen" class="text-xs tabular-nums text-muted-foreground">{{ pieceTotal }} / maks {{ maxQty }} dipilih</span>
                    </div>

                    <div v-if="loading" class="flex flex-wrap gap-2">
                        <Skeleton v-for="n in 6" :key="n" class="h-8 w-24" />
                    </div>
                    <p v-else-if="loadFailed" class="text-xs text-destructive">Senarai piece tidak dapat dimuat. Anda masih boleh menetapkan kuantiti di bawah.</p>
                    <p v-else-if="choice === ''" class="text-xs text-muted-foreground">Pilih cawangan dahulu.</p>
                    <p v-else-if="sortedPieces.length === 0" class="text-xs text-muted-foreground">Tiada piece bebas di {{ pieceStore }} (mungkin transit atau ditempah). Tetapkan kuantiti di bawah.</p>

                    <div v-else class="flex flex-wrap gap-2">
                        <div v-for="p in sortedPieces" :key="pieceKey(p)" class="inline-flex items-center">
                            <button
                                type="button"
                                :class="cn(CHIP, pieceKey(p) in selectedPieces && CHIP_ON, pieceKey(p) in selectedPieces && p.stock > 1 && 'rounded-r-none')"
                                :disabled="!(pieceKey(p) in selectedPieces) && atCap"
                                :title="isMatch(p) ? 'Padan: saiz ini habis di cawangan anda tetapi masih laku' : undefined"
                                @click="togglePiece(p)"
                            >
                                <Ruler class="size-3 text-muted-foreground" />
                                {{ p.size }}
                                <span v-if="p.weight" class="text-muted-foreground">· {{ weightText(p.weight) }}</span>
                                <span class="tabular-nums text-muted-foreground">×{{ p.stock }}</span>
                                <span v-if="isMatch(p)" class="rounded bg-emerald-500/15 px-1 text-[10px] text-emerald-600 dark:text-emerald-400">Padan</span>
                            </button>
                            <span v-if="pieceKey(p) in selectedPieces && p.stock > 1" class="inline-flex h-[30px] items-center gap-1 rounded-r-md border border-l-0 border-primary bg-primary/10 px-1">
                                <button type="button" class="rounded p-0.5 hover:bg-accent" aria-label="Kurang" @click="stepPiece(p, -1)"><Minus class="size-3" /></button>
                                <span class="min-w-3 text-center text-xs tabular-nums">{{ selectedPieces[pieceKey(p)] }}</span>
                                <button type="button" class="rounded p-0.5 hover:bg-accent disabled:opacity-40" aria-label="Tambah" :disabled="atCap || selectedPieces[pieceKey(p)] >= p.stock" @click="stepPiece(p, 1)"><Plus class="size-3" /></button>
                            </span>
                        </div>
                    </div>

                    <!-- Tiada piece dipilih: kuantiti manual -->
                    <InputGroup v-if="pieceTotal === 0 && choice !== ''">
                        <InputGroupAddon><Hash /></InputGroupAddon>
                        <InputGroupInput v-model="qty" type="number" min="1" :max="maxQty" inputmode="numeric" placeholder="Kuantiti" aria-label="Kuantiti dalam piece" />
                        <InputGroupAddon align="inline-end">maks {{ maxQty }} pcs</InputGroupAddon>
                    </InputGroup>
                </section>

                <!-- Saiz (order / demand): satu baris setiap saiz -->
                <section v-if="!isTransfer" class="flex flex-col gap-2">
                    <h3 class="text-xs font-medium text-muted-foreground">Saiz yang habis tetapi laku (3 bulan)</h3>

                    <div v-if="loading" class="flex flex-wrap gap-2">
                        <Skeleton v-for="n in 5" :key="n" class="h-8 w-16" />
                    </div>
                    <p v-else-if="soldOutSizes.length === 0" class="text-xs text-muted-foreground">
                        {{ loadFailed ? 'Senarai saiz tidak dapat dimuat.' : 'Tiada saiz yang habis dan laku.' }} Tambah saiz sendiri di bawah, atau hantar tanpa saiz.
                    </p>
                    <div v-else class="flex flex-wrap gap-2">
                        <button
                            v-for="s in soldOutSizes"
                            :key="s.size"
                            type="button"
                            :class="cn(CHIP, s.size in selectedSizes && CHIP_ON)"
                            :disabled="activeKeys.has(s.size.toLowerCase())"
                            :title="activeKeys.has(s.size.toLowerCase()) ? 'Sudah ada permintaan aktif untuk saiz ini' : `Terjual ${s.sold_3m} dalam 3 bulan, stok 0`"
                            @click="toggleSize(s.size)"
                        >
                            <Check v-if="s.size in selectedSizes" class="size-3 text-primary" />
                            {{ s.size }}
                            <span class="tabular-nums text-muted-foreground">laku {{ s.sold_3m }}</span>
                            <span v-if="activeKeys.has(s.size.toLowerCase())" class="rounded bg-muted px-1 text-[10px] text-muted-foreground">Sudah diminta</span>
                        </button>
                    </div>

                    <InputGroup>
                        <InputGroupAddon><Ruler /></InputGroupAddon>
                        <InputGroupInput v-model="extraSize" maxlength="60" placeholder="Saiz lain, cth: 11, 12" aria-label="Tambah saiz lain" autocomplete="off" @keydown.enter.prevent="addExtraSizes" />
                        <InputGroupAddon align="inline-end">
                            <InputGroupButton type="button" size="icon-xs" aria-label="Tambah saiz" :disabled="extraSize.trim() === ''" @click="addExtraSizes"><Plus /></InputGroupButton>
                        </InputGroupAddon>
                    </InputGroup>

                    <!-- Saiz dipilih + kuantiti setiap satu -->
                    <ul v-if="Object.keys(selectedSizes).length > 0" class="flex flex-col divide-y rounded-md border">
                        <li v-for="[size, n] in sizeEntries" :key="size" class="flex items-center gap-3 px-3 py-1.5 text-sm">
                            <span class="flex-1 font-medium">Saiz {{ size }}</span>
                            <span class="inline-flex items-center gap-1">
                                <button type="button" class="rounded p-1 hover:bg-accent" aria-label="Kurang" @click="n <= 1 ? toggleSize(size) : setSizeQty(size, n - 1)"><Minus class="size-3.5" /></button>
                                <input :value="n" type="number" min="1" max="1000" class="w-10 rounded border bg-transparent py-0.5 text-center text-sm tabular-nums" :aria-label="`Kuantiti saiz ${size}`" @input="setSizeQty(size, Number(($event.target as HTMLInputElement).value))" />
                                <button type="button" class="rounded p-1 hover:bg-accent" aria-label="Tambah" @click="setSizeQty(size, n + 1)"><Plus class="size-3.5" /></button>
                            </span>
                            <button type="button" class="text-xs text-muted-foreground hover:text-foreground" @click="toggleSize(size)">Buang</button>
                        </li>
                    </ul>

                    <!-- Tiada saiz: kuantiti sahaja -->
                    <InputGroup v-else>
                        <InputGroupAddon><Hash /></InputGroupAddon>
                        <InputGroupInput v-model="qty" type="number" min="1" max="1000" inputmode="numeric" placeholder="Kuantiti (tanpa saiz)" aria-label="Kuantiti dalam piece" />
                        <InputGroupAddon align="inline-end">pcs</InputGroupAddon>
                    </InputGroup>

                    <InputGroup>
                        <InputGroupAddon><Scale /></InputGroupAddon>
                        <InputGroupInput v-model="weight" maxlength="20" placeholder="Berat, cth: 2.5 (untuk semua saiz)" aria-label="Berat dalam gram" autocomplete="off" />
                        <InputGroupAddon align="inline-end">g</InputGroupAddon>
                    </InputGroup>
                </section>

                <!-- Nota / remark -->
                <section class="flex flex-col gap-2">
                    <InputGroup>
                        <InputGroupAddon><MessageSquare /></InputGroupAddon>
                        <InputGroupInput v-model="remark" maxlength="255" :placeholder="isTransfer ? 'Nota (pilihan)' : 'Remark (pilihan)'" aria-label="Nota" autocomplete="off" />
                    </InputGroup>

                    <label v-if="!isTransfer" class="flex cursor-pointer items-center gap-2 text-sm" for="sheet-critical" title="Tanda Stok Kritikal supaya Back Office nampak dahulu">
                        <Switch id="sheet-critical" v-model="critical" />
                        Stok kritikal
                    </label>
                </section>
            </div>

            <SheetFooter class="gap-2 border-t p-4">
                <p class="text-xs text-muted-foreground" aria-live="polite">{{ summary }}</p>
                <p v-if="error" class="text-sm text-destructive" role="alert">{{ error }}</p>
                <div class="flex justify-end gap-2">
                    <Button type="button" variant="ghost" size="sm" :disabled="submitting" @click="open = false">Batal</Button>
                    <Button type="button" size="sm" :disabled="!canSubmit" @click="submit">
                        <Spinner v-if="submitting" />
                        {{ BUTTON[mode].submit }}
                    </Button>
                </div>
            </SheetFooter>
        </SheetContent>
    </Sheet>
</template>
