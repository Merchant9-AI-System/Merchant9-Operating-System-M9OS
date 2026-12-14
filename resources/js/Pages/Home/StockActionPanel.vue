<script setup lang="ts">
import { Deferred, router, usePage } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight, PackageCheck } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import ImagePreview from '@/components/ImagePreview.vue';
import BlurFade from '@/components/inspira/BlurFade.vue';
import SpotlightCard from '@/components/inspira/SpotlightCard.vue';
import PresetChips from '@/components/restock/PresetChips.vue';
import { AlertDialog, AlertDialogAction, AlertDialogCancel, AlertDialogContent, AlertDialogDescription, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle } from '@/components/ui/alert-dialog';
import { Button, buttonVariants } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Skeleton } from '@/components/ui/skeleton';
import { Spinner } from '@/components/ui/spinner';
import { csrfHeaders } from '@/lib/csrf';
import { useHomeModules } from '@/lib/homeModules';
import { cn } from '@/lib/utils';
import StockActionSheet from './StockActionSheet.vue';
import StockBadgeHint from './StockBadgeHint.vue';

interface BadgeHint {
    title: string;
    body: string;
    tip?: string | null;
}

// Tindakan Stok (rujuk App\Support\HomeSummary\StockActionFeed), empat tab: Cadangan tindakan (design yang perlu transfer keluar / minta transfer /
// order, 10 sehalaman), Perlu dihantar, Akan diterima dan Lapuk (transfer berjalan dengan butang approve / reject / received; senarai Akan diterima
// turut memuatkan keping Transit di JEMiSys tanpa rekod m9os - paparan sahaja). Cadangan dikira server (App\Support\RestockSuggester - peraturan
// sama dgn panel Restock Analysis); borang Request/Transfer ialah komponen panel itu.
interface TransferOption {
    store_code: string;
    label: string;
    title: string;
    max: number;
    suggested: number;
}

interface Suggestion {
    kind: 'give' | 'transfer' | 'order' | 'check' | 'waiting';
    shortfall: number;
    incoming: number;
    from?: string[];
    available: number;
    surplus: number;
    also_order: boolean;
    options: TransferOption[];
}

interface ActionRow {
    code: string;
    store: string;
    name: string | null;
    category: string | null;
    image_url: string | null;
    verdict: string;
    stock: number;
    target_stock: number;
    gap: number;
    sold_3m: number;
    suggestion: Suggestion;
    can_request: boolean;
    can_transfer: boolean;
}

interface RunningTransfer {
    id: number | string;
    number: string | null;
    code: string;
    name: string | null;
    image_url: string | null;
    from: string;
    to: string;
    qty: number;
    // null = keping Transit di JEMiSys tanpa rekod m9os.
    status: string | null;
    requested_at: string | null;
    requested_by?: string | null;
    age_days: number | null;
    source: 'm9os' | 'jemisys';
    notes: string | null;
    // Bukti cermin JEMiSys (null jika cermin tak dapat dibaca).
    evidence: { state: string; received: number; in_transit: number; outstanding: number; label: string | null } | null;
    actions: { approve: boolean; reject: boolean; receive: boolean };
}

interface StockAction {
    available: boolean;
    scope_label: string;
    rows: ActionRow[];
    page: number;
    last_page: number;
    total: number;
    // Pintasan aktif (kunci PRESET_CHIPS; null = tiada).
    preset: string | null;
    send: RunningTransfer[];
    receive: RunningTransfer[];
    stale: RunningTransfer[];
    send_total: number;
    receive_total: number;
    stale_total: number;
}

type TabKey = 'suggest' | 'send' | 'receive' | 'stale';

const page = usePage<{ stockAction?: StockAction | null; period?: string; rankingPeriod?: string }>();
const { has, orderStyle } = useHomeModules();
const enabled = computed(() => has('stock_action'));
const data = computed(() => page.props.stockAction ?? null);
const loading = ref(false);
const busyId = ref<number | string | null>(null);

// Pilihan pukal (id transfer m9os pada tab semasa sahaja; baris tanpa rekod m9os tiada butang jadi tidak boleh dipilih).
const selected = ref<number[]>([]);

// Transfer yang baru berjaya diproses: disembunyikan serta-merta di pelayar sementara data sebenar dimuat semula di latar belakang
// (muat semula penuh perlahan kerana menyemak silang cermin JEMiSys). Dikosongkan selepas data baharu tiba.
const handledIds = ref<(number | string)[]>([]);
const isHandled = (t: RunningTransfer): boolean => handledIds.value.includes(t.id);

// Tab lalai = yang ada kerja: perlu dihantar dahulu, kemudian akan diterima, kemudian cadangan. Pilihan pengguna dikekalkan selepas muat semula.
const tab = ref<TabKey | null>(null);
const activeTab = computed<TabKey>(() => {
    if (tab.value) {
        return tab.value;
    }

    const d = data.value;

    if (d && d.send_total > 0) {
        return 'send';
    }

    if (d && d.receive_total > 0) {
        return 'receive';
    }

    return 'suggest';
});

const tabs = computed(() => {
    const d = data.value;

    const left = (key: 'send' | 'receive' | 'stale') => Math.max((d?.[`${key}_total`] ?? 0) - (d?.[key].filter(isHandled).length ?? 0), 0);

    return [
        { key: 'suggest' as TabKey, title: 'Cadangan tindakan', count: d?.total ?? 0, sub: 'transfer, minta atau order' },
        { key: 'send' as TabKey, title: 'Perlu dihantar', count: left('send'), sub: 'cawangan ini penghantar' },
        { key: 'receive' as TabKey, title: 'Akan diterima', count: left('receive'), sub: 'termasuk daripada HQ' },
        { key: 'stale' as TabKey, title: 'Lapuk', count: left('stale'), sub: '>14 hari tiada bukti' },
    ];
});

function selectTab(key: TabKey): void {
    tab.value = key;
    selected.value = [];
}

// Halaman bagi tab transfer (10 sehalaman, di sisi pelayar - senarai tab sudah dimuat penuh); pilihan pukal hanya untuk halaman dipaparkan.
const TRANSFER_PER_PAGE = 10;
const transferPage = ref<Record<'send' | 'receive' | 'stale', number>>({ send: 1, receive: 1, stale: 1 });

function goToTransferPage(target: number): void {
    if (activeTab.value !== 'suggest') {
        transferPage.value = { ...transferPage.value, [activeTab.value]: target };
        selected.value = [];
    }
}

const transferList = computed<RunningTransfer[]>(() => {
    const d = data.value;

    return !d || activeTab.value === 'suggest' ? [] : d[activeTab.value].filter((t) => !isHandled(t));
});

const transferLastPage = computed(() => Math.max(1, Math.ceil(transferList.value.length / TRANSFER_PER_PAGE)));
const transferCurrentPage = computed(() => (activeTab.value === 'suggest' ? 1 : Math.min(transferPage.value[activeTab.value], transferLastPage.value)));
const visibleTransfers = computed<RunningTransfer[]>(() => transferList.value.slice((transferCurrentPage.value - 1) * TRANSFER_PER_PAGE, transferCurrentPage.value * TRANSFER_PER_PAGE));

const transferTotal = computed(() => {
    const d = data.value;

    return !d || activeTab.value === 'suggest' ? 0 : Math.max(d[`${activeTab.value}_total` as 'send_total' | 'receive_total' | 'stale_total'] - d[activeTab.value].filter(isHandled).length, 0);
});

type BulkAction = 'approve' | 'receive' | 'reject';

const BULK_LIMIT = 50;

// Baris yang boleh dipilih = ada sekurang-kurangnya satu tindakan yang dibenarkan.
const selectableIds = computed<number[]>(() =>
    visibleTransfers.value.filter((t): t is RunningTransfer & { id: number } => typeof t.id === 'number' && (t.actions.approve || t.actions.receive || t.actions.reject)).map((t) => t.id),
);
const selectedRows = computed(() => visibleTransfers.value.filter((t): t is RunningTransfer & { id: number } => typeof t.id === 'number' && selected.value.includes(t.id)));
const headerCheck = computed<boolean | 'indeterminate'>(() => {
    if (selected.value.length === 0) {
        return false;
    }

    return selectableIds.value.length > 0 && selected.value.length >= selectableIds.value.length ? true : 'indeterminate';
});

// Bilangan baris terpilih yang LAYAK bagi setiap tindakan (yang tidak layak dilangkau; pelayan menyemak semula).
const bulkEligible = computed<Record<BulkAction, (RunningTransfer & { id: number })[]>>(() => ({
    approve: selectedRows.value.filter((t) => t.actions.approve),
    receive: selectedRows.value.filter((t) => t.actions.receive),
    reject: selectedRows.value.filter((t) => t.actions.reject),
}));

function toggleRow(id: number, on: boolean): void {
    selected.value = on ? [...new Set([...selected.value, id])] : selected.value.filter((x) => x !== id);
}

function toggleAll(on: boolean): void {
    selected.value = on ? selectableIds.value : [];
}

const BULK: Record<BulkAction, { label: string; title: string; confirm: string; destructive: boolean; describe: string }> = {
    approve: { label: 'Approve', title: 'Luluskan transfer terpilih?', confirm: 'Ya, luluskan', destructive: false, describe: 'Status setiap transfer akan dikemas kini kepada In Transit (barang dihantar).' },
    receive: { label: 'Received', title: 'Tanda sudah diterima?', confirm: 'Ya, sudah diterima', destructive: false, describe: 'Pastikan semua piece sudah sampai. Setiap transfer akan ditanda Received.' },
    reject: { label: 'Cancel', title: 'Batalkan transfer terpilih?', confirm: 'Ya, batalkan', destructive: true, describe: 'Transfer akan dibatalkan dan tidak boleh dipulihkan. Ia tidak menarik balik penghantaran yang sudah dibuat di JEMiSys.' },
};

const bulkPending = ref<BulkAction | null>(null);
const bulkBusy = ref(false);
// Buka/tutup dialog dipisahkan drpd `bulkPending`: AlertDialogAction menutup dialog SEBELUM pengendali @click kita berjalan, jadi jika
// penutupan terus mengosongkan `bulkPending`, runBulk() membacanya sebagai null dan tiada apa berlaku. `bulkPending` dikosongkan
// selepas itu (watch di bawah - berjalan selepas pengendali klik selesai).
const bulkDialogOpen = ref(false);

watch(bulkDialogOpen, (open) => {
    if (!open) {
        bulkPending.value = null;
    }
});

function askBulk(action: BulkAction): void {
    if (!bulkBusy.value && busyId.value === null && bulkEligible.value[action].length > 0) {
        bulkPending.value = action;
        bulkDialogOpen.value = true;
    }
}

async function runBulk(): Promise<void> {
    const action = bulkPending.value;

    bulkPending.value = null;

    if (action === null || bulkBusy.value) {
        return;
    }

    const ids = bulkEligible.value[action].map((t) => t.id);

    bulkBusy.value = true;

    try {
        const response = await fetch('/home/stock-transfers/bulk', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...csrfHeaders() },
            body: JSON.stringify({ action, ids }),
        });
        const body = response.headers.get('content-type')?.includes('json') ? await response.json() : null;

        if (!response.ok) {
            toast.error(body?.message ?? (response.status === 403 ? 'Anda tidak dibenarkan melakukan tindakan ini.' : 'Tindakan pukal gagal. Cuba lagi.'));

            return;
        }

        const results = body.results as { id: number; number: string | null; ok: boolean; message: string }[];
        const failures = results.filter((r) => !r.ok);

        handledIds.value = [...handledIds.value, ...results.filter((r) => r.ok).map((r) => r.id)];

        if (failures.length === 0) {
            toast.success(body.message);
        } else {
            toast.warning(body.message, { description: failures.slice(0, 5).map((f) => `${f.number ?? 'Transfer'}: ${f.message}`).join('\n') });
        }
    } catch {
        toast.error('Tindakan pukal gagal. Semak sambungan dan cuba lagi.');
    } finally {
        bulkBusy.value = false;
        selected.value = [];
        refresh(true);
    }
}

const EMPTY: Record<Exclude<TabKey, 'suggest'>, string> = {
    send: 'Tiada transfer yang menunggu untuk dihantar.',
    receive: 'Tiada barang yang sedang ditunggu.',
    stale: 'Tiada transfer lapuk.',
};

// Lencana status ikut token tema /home.
const VERDICT_CLASS: Record<string, string> = {
    'Perlu Restock (Sold Out)': 'bg-[var(--h-bad)]/20 text-[var(--h-bad)]',
    'Perlu Restock': 'bg-[var(--h-warn)]/20 text-[var(--h-warn)]',
    Overstock: 'bg-[var(--h-gold2)]/20 text-[var(--h-gold)]',
};
const VERDICT_SHORT: Record<string, string> = { 'Perlu Restock (Sold Out)': 'Sold Out', 'Perlu Restock': 'Perlu Restock', Overstock: 'Overstock' };

// Halaman: muat semula modul ini sahaja (partial reload); parameter modul lain dikekalkan dlm URL.
function goTo(target: number): void {
    visitFeed(feedQuery(target, data.value?.preset ?? null));
}

// Pintasan (sama dengan badge pintasan di Restock Analysis): Cadangan + susunan (+ baharu) sekali gus.
const PRESET_CHIPS = [
    { key: 'urgent', label: 'Paling mendesak', hint: 'Sold Out dan Perlu Restock - kekurangan terbesar dahulu' },
    { key: 'selling-fast', label: 'Laris, stok tinggal sikit', hint: 'Perlu Restock - jualan 1 bulan tertinggi, stok paling singkat cukup' },
    { key: 'running-out', label: 'Laju habis', hint: 'Perlu Restock - stok paling singkat cukup (bulan) dahulu' },
    { key: 'new-sold-out', label: 'Baru Sold Out', hint: 'Menjadi Sold Out pada kemas kini terakhir' },
    { key: 'old-sold-out', label: 'Sold Out lama', hint: 'Sold Out - jualan terakhir paling lama dahulu (mungkin design mati)' },
    { key: 'overstock', label: 'Lebihan stok', hint: 'Overstock - stok paling banyak dahulu (calon dipindahkan)' },
];

function feedQuery(pageNumber: number, preset: string | null): Record<string, unknown> {
    return {
        stock_action_page: pageNumber,
        stock_action_preset: preset ?? undefined,
        period: page.props.period,
        ranking_period: page.props.rankingPeriod,
    };
}

function selectPreset(key: string): void {
    visitFeed(feedQuery(1, key === data.value?.preset ? null : key));
}

function visitFeed(query: Record<string, unknown>): void {
    router.get('/home', query, {
        only: ['stockAction'],
        preserveState: true,
        preserveScroll: true,
        replace: true,
        onStart: () => (loading.value = true),
        onFinish: () => (loading.value = false),
    });
}

// `silent` = muat semula di latar belakang tanpa menyuramkan senarai (selepas tindakan butang; baris sudah dikemas kini di pelayar).
function refresh(silent = false): void {
    router.reload({
        // Processed Jobsheet (jika dipasang) dimuat semula sekali supaya tindakan yang baru dibuat terus kelihatan di situ.
        only: has('u_jobsheet') ? ['stockAction', 'universalJobsheet'] : ['stockAction'],
        onStart: () => (loading.value = !silent),
        onFinish: () => {
            loading.value = false;
            handledIds.value = [];
        },
    });
}

// Approve / received / reject sebuah transfer - SETIAP tindakan disahkan dahulu melalui AlertDialog (tindakan mengubah status transfer).
type ActionKey = 'approve' | 'receive' | 'reject';

const ACTIONS: Record<ActionKey, { path: string; title: string; confirm: string; destructive: boolean; describe: (t: RunningTransfer) => string }> = {
    approve: {
        path: 'advance',
        title: 'Luluskan transfer?',
        confirm: 'Ya, luluskan',
        destructive: false,
        describe: (t) => `Status ${t.number} akan dikemas kini kepada In Transit (barang dihantar daripada ${t.from} ke ${t.to}).`,
    },
    receive: {
        path: 'receive',
        title: 'Tanda sudah diterima?',
        confirm: 'Ya, sudah diterima',
        destructive: false,
        describe: (t) => `Pastikan ${t.qty} unit ${t.code} sudah sampai di ${t.to}. Status ${t.number} akan ditanda Received${t.status === 'Requested' ? ' terus (melangkau In Transit)' : ''}.`,
    },
    reject: {
        path: 'cancel',
        title: 'Batalkan transfer?',
        confirm: 'Ya, batalkan',
        destructive: true,
        describe: (t) => `${t.number} akan dibatalkan dan tidak boleh dipulihkan. Ia tidak menarik balik penghantaran yang sudah dibuat di JEMiSys.`,
    },
};

// Status m9os selepas tindakan disahkan (dipaparkan sebagai "Requested -> In Transit" dlm dialog pengesahan).
const STATUS_AFTER: Record<ActionKey, string> = { approve: 'In Transit', receive: 'Received', reject: 'Cancelled' };

// Butiran bukti JEMiSys utk dialog: bilangan unit mengikut keadaan (hanya yang bermakna).
function evidenceBreakdown(t: RunningTransfer): string[] {
    const e = t.evidence;

    if (!e) {
        return [];
    }

    return [e.received > 0 ? `${e.received} diterima` : '', e.in_transit > 0 ? `${e.in_transit} dalam transit` : '', e.outstanding > 0 ? `${e.outstanding} belum dihantar` : ''].filter(Boolean);
}

// Tindakan yang menunggu pengesahan (null = dialog tertutup).
const pending = ref<{ transfer: RunningTransfer; action: ActionKey } | null>(null);
// Sama spt `bulkDialogOpen`: dialog ditutup oleh AlertDialogAction SEBELUM confirmPending() berjalan - jangan kosongkan `pending` serta-merta.
const dialogOpen = ref(false);

watch(dialogOpen, (open) => {
    if (!open) {
        pending.value = null;
    }
});

function ask(transfer: RunningTransfer, action: ActionKey): void {
    if (busyId.value === null) {
        pending.value = { transfer, action };
        dialogOpen.value = true;
    }
}

function confirmPending(): void {
    const current = pending.value;

    pending.value = null;

    if (current) {
        void act(current.transfer as RunningTransfer & { id: number }, current.action);
    }
}

async function act(transfer: RunningTransfer & { id: number }, action: ActionKey): Promise<void> {
    const spec = ACTIONS[action];

    if (busyId.value !== null) {
        return;
    }

    busyId.value = transfer.id;

    try {
        const response = await fetch(`/home/stock-transfers/${transfer.id}/${spec.path}`, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...csrfHeaders() },
        });
        const body = response.headers.get('content-type')?.includes('json') ? await response.json() : null;

        if (!response.ok) {
            toast.error(body?.message ?? (response.status === 403 ? 'Anda tidak dibenarkan melakukan tindakan ini.' : 'Tindakan gagal. Cuba lagi.'));
        } else {
            toast.success(body.message);
            handledIds.value = [...handledIds.value, transfer.id];
        }
    } catch {
        toast.error('Tindakan gagal. Semak sambungan dan cuba lagi.');
    } finally {
        busyId.value = null;
        selected.value = [];
        refresh(true);
    }
}

const STATUS_CLASS: Record<string, string> = {
    Requested: 'bg-[var(--h-warn)]/20 text-[var(--h-warn)]',
    'In Transit': 'bg-[var(--h-gold2)]/20 text-[var(--h-gold)]',
};

// Bukti cermin JEMiSys: hijau = barang sudah bergerak; kuning = belum / separa.
const EVIDENCE_CLASS: Record<string, string> = {
    dalam_perjalanan: 'bg-[var(--h-good)]/20 text-[var(--h-good)]',
    sebahagian: 'bg-[var(--h-warn)]/20 text-[var(--h-warn)]',
    belum: 'bg-[var(--h-line)] text-[var(--h-soft)]',
};

// Penerangan hover card bagi lencana pada baris transfer.
function statusHint(t: RunningTransfer): BadgeHint {
    if (t.status === 'Requested') {
        return {
            title: 'Status m9os: Requested',
            body: `Permintaan memindahkan ${t.qty} unit ${t.code} daripada ${t.from} ke ${t.to} sudah direkod, tetapi belum ditanda dihantar.`,
            tip: `Cawangan penghantar (${t.from}) tekan Approve selepas barang keluar. Cancel membatalkan permintaan ini.`,
        };
    }

    if (t.status === 'In Transit') {
        return {
            title: 'Status m9os: In Transit',
            body: `Penghantar (${t.from}) sudah Approve. Barang sedang dalam perjalanan ke ${t.to}.`,
            tip: `Cawangan penerima (${t.to}) tekan Received bila barang sampai.`,
        };
    }

    return { title: `Status m9os: ${t.status}`, body: 'Status rekod transfer ini dalam m9os.', tip: null };
}

const NO_RECORD_HINT: BadgeHint = {
    title: 'Tiada rekod m9os',
    body: 'Barang berstatus Transit di JEMiSys tetapi tiada rekod transfer di m9os (contohnya dihantar terus daripada HQ).',
    tip: 'Paparan sahaja, tiada butang tindakan. Tandakan penerimaan di JEMiSys seperti biasa.',
};

function evidenceHint(t: RunningTransfer): BadgeHint | null {
    const e = t.evidence;

    if (!e) {
        return null;
    }

    const footer = 'Disemak silang dengan jadual cermin JEMiSys, dikemas kini mengikut sync terakhir.';

    if (e.state === 'dalam_perjalanan') {
        return {
            title: 'Dalam transit di JEMiSys',
            body: `${e.in_transit} unit ${t.code} sudah berstatus Transit di JEMiSys, jadi barang sudah keluar daripada ${t.from}.`,
            tip: t.status === 'Requested'
                ? `Status m9os masih Requested. Penghantar boleh Approve untuk mengemas kininya dan ${t.to} boleh terus tanda Received bila barang sampai. ${footer}`
                : footer,
        };
    }

    if (e.state === 'sebahagian') {
        return {
            title: 'Dihantar sebahagian',
            body: `Daripada ${t.qty} unit: ${e.received} sudah diterima di ${t.to}, ${e.in_transit} dalam transit dan ${e.outstanding} belum dihantar di JEMiSys.`,
            tip: `Transfer kekal di senarai sehingga semua unit diterima. ${footer}`,
        };
    }

    if (e.state === 'belum') {
        return {
            title: 'Belum dihantar di JEMiSys',
            body: `Tiada piece ${t.code} berstatus Transit daripada ${t.from} ke ${t.to} di JEMiSys. Barang belum keluar, atau staf belum membuat transit di JEMiSys.`,
            tip: `Cancel masih dibenarkan sebelum barang keluar. ${footer}`,
        };
    }

    return null;
}

function donorText(options: TransferOption[]): string {
    const shown = options.slice(0, 3).map((o) => `${o.store_code} (${o.max})`).join(', ');

    return options.length > 3 ? `${shown} +${options.length - 3}` : shown;
}

function summary(row: ActionRow): string {
    const s = row.suggestion;

    switch (s.kind) {
        case 'give':
            return `Boleh beri ke ${s.options.map((o) => `${o.store_code} (${o.label})`).join(', ')}`;
        case 'transfer':
            return `Boleh minta daripada ${donorText(s.options)}`;
        case 'waiting':
            return `Menunggu ${s.incoming} piece daripada ${(s.from ?? []).join(', ')}`;
        case 'check':
            return `Jualan perlahan (${row.sold_3m} dalam 3 bulan) - semak dahulu`;
        default:
            return `Tiada cawangan lain berstok lebih - terjual ${row.sold_3m} dalam 3 bulan`;
    }
}
</script>

<template>
    <section v-if="enabled" id="section-stock_action" class="flex flex-col gap-3" :style="orderStyle('stock_action')">
        <BlurFade class="flex items-center gap-3">
            <h2 class="flex items-center gap-2 text-xs font-medium uppercase tracking-[0.18em] text-[var(--h-muted)]">
                <PackageCheck class="size-3.5 text-[var(--h-gold)]" />
                Tindakan Stok
                <span v-if="data" class="rounded-full bg-[var(--h-fill)] px-2 py-0.5 text-[10px] normal-case tracking-normal text-[var(--h-soft)]">{{ data.scope_label }}</span>
            </h2>
            <span class="h-px flex-1 bg-[var(--h-line)]" />
        </BlurFade>

        <Deferred data="stockAction">
            <template #fallback>
                <div class="flex flex-col gap-3 rounded-lg border border-[var(--h-line)] p-5">
                    <Skeleton class="h-6 w-56 bg-[var(--h-line)]" />
                    <Skeleton v-for="n in 4" :key="n" class="h-12 w-full bg-[var(--h-line)]" />
                </div>
            </template>

            <BlurFade v-if="data" :delay="0.05">
                <SpotlightCard class="flex flex-col gap-5 rounded-lg border border-[var(--h-line)] bg-[var(--h-panel)] p-5" :class="loading && 'opacity-60'">
                    <!-- Empat tab: cadangan tindakan, perlu dihantar, akan diterima, lapuk -->
                    <div role="tablist" aria-label="Tindakan stok" class="grid grid-cols-2 gap-px overflow-hidden rounded-md border border-[var(--h-line)] bg-[var(--h-line)] sm:grid-cols-4">
                        <button
                            v-for="t in tabs"
                            :key="t.key"
                            type="button"
                            role="tab"
                            :aria-selected="activeTab === t.key"
                            class="relative flex flex-col gap-0.5 p-3 text-left transition-colors focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-inset focus-visible:ring-[var(--h-gold)]"
                            :class="activeTab === t.key ? 'bg-[var(--h-sel)]' : 'bg-[var(--h-panel)] hover:bg-[var(--h-hover2)]'"
                            @click="selectTab(t.key)"
                        >
                            <span class="text-xs" :class="activeTab === t.key ? 'text-[var(--h-fg)]' : 'text-[var(--h-muted)]'">{{ t.title }}</span>
                            <span class="text-xl font-medium tabular-nums" :class="t.key === 'stale' ? 'text-[var(--h-muted)]' : 'text-[var(--h-gold)]'">{{ t.count }}</span>
                            <span class="text-[11px] text-[var(--h-muted)]">{{ t.sub }}</span>
                            <span v-if="activeTab === t.key" class="absolute inset-x-0 bottom-0 h-0.5 bg-[var(--h-gold)]" />
                        </button>
                    </div>

                    <!-- Transfer berjalan (Perlu dihantar / Akan diterima / Lapuk): approve / reject (Requested) dan received -->
                    <div v-if="activeTab !== 'suggest'" role="tabpanel" class="flex flex-col gap-2">
                        <p v-if="transferList.length === 0" class="rounded-md border border-dashed border-[var(--h-line)] px-4 py-6 text-center text-sm text-[var(--h-muted)]">
                            {{ EMPTY[activeTab] }}
                        </p>

                        <!-- Pukal: pilih beberapa transfer, kemudian satu tindakan (setiap satu disemak semula oleh pelayan) -->
                        <div v-if="selectableIds.length > 0" class="flex flex-wrap items-center gap-3 px-1 text-xs text-[var(--h-muted)]">
                            <label class="flex cursor-pointer items-center gap-2">
                                <Checkbox :model-value="headerCheck" aria-label="Pilih semua transfer pada tab ini" :disabled="bulkBusy" @update:model-value="(v) => toggleAll(v === true)" />
                                <span>{{ selected.length > 0 ? `${selected.length} dipilih` : 'Pilih semua' }}</span>
                            </label>
                            <template v-if="selected.length > 0">
                                <span class="h-4 w-px bg-[var(--h-line)]" />
                                <Button
                                    v-for="key in (['approve', 'receive', 'reject'] as BulkAction[])"
                                    :key="key"
                                    type="button"
                                    size="sm"
                                    :variant="key === 'approve' ? 'default' : key === 'reject' ? 'outline' : 'secondary'"
                                    :class="key === 'reject' && 'bg-card'"
                                    :disabled="bulkBusy || busyId !== null || bulkEligible[key].length === 0"
                                    :title="bulkEligible[key].length === 0 ? 'Tiada transfer terpilih yang layak' : `${bulkEligible[key].length} daripada ${selected.length} layak`"
                                    @click="askBulk(key)"
                                >
                                    <Spinner v-if="bulkBusy" />
                                    {{ BULK[key].label }} ({{ bulkEligible[key].length }})
                                </Button>
                                <button type="button" class="underline-offset-2 hover:underline" @click="selected = []">Kosongkan</button>
                            </template>
                        </div>

                        <div v-if="transferList.length > 0" class="flex flex-col rounded-md border border-[var(--h-line)]">
                            <div v-for="t in visibleTransfers" :key="t.id" class="flex flex-wrap items-center gap-3 border-b border-[var(--h-line)] px-4 py-3 last:border-b-0" :class="activeTab === 'stale' && 'text-[var(--h-muted)]'">
                                <Checkbox
                                    v-if="typeof t.id === 'number' && (t.actions.approve || t.actions.receive || t.actions.reject)"
                                    :model-value="selected.includes(t.id)"
                                    :aria-label="`Pilih ${t.code}`"
                                    :disabled="bulkBusy || (!selected.includes(t.id) && selected.length >= BULK_LIMIT)"
                                    @update:model-value="(v) => toggleRow(t.id as number, v === true)"
                                />
                                <span v-else-if="selectableIds.length > 0" class="size-4 shrink-0" aria-hidden="true" />
                                <ImagePreview :src="t.image_url" :alt="t.code" class="size-10 shrink-0 rounded" />
                                <div class="min-w-0 flex-1 basis-56">
                                    <div class="flex flex-wrap items-center gap-2 text-sm text-[var(--h-fg)]">
                                        <span class="font-medium">{{ t.code }}</span>
                                        <StockBadgeHint v-if="t.status" :text="t.status" :badge-class="STATUS_CLASS[t.status] ?? 'bg-[var(--h-line)] text-[var(--h-soft)]'" :hint="statusHint(t)" />
                                        <StockBadgeHint v-else text="Tiada rekod m9os" badge-class="bg-[var(--h-line)] text-[var(--h-soft)]" :hint="NO_RECORD_HINT" />
                                        <StockBadgeHint
                                            v-if="t.evidence?.label && evidenceHint(t)"
                                            :text="t.evidence.label"
                                            :badge-class="EVIDENCE_CLASS[t.evidence.state] ?? 'bg-[var(--h-line)] text-[var(--h-soft)]'"
                                            :hint="evidenceHint(t) as BadgeHint"
                                        />
                                    </div>
                                    <p class="text-xs text-[var(--h-muted)]">
                                        {{ t.from }} → {{ t.to }} · {{ t.qty }} unit<template v-if="t.requested_at"> · {{ t.requested_at }}<template v-if="t.age_days !== null"> ({{ t.age_days }} hari)</template></template><template v-if="t.name"> · {{ t.name }}</template>
                                    </p>
                                    <p v-if="t.notes" class="text-xs text-[var(--h-faint)]">{{ t.notes }}</p>
                                </div>
                                <div class="flex shrink-0 gap-2">
                                    <Button v-if="t.actions.approve" type="button" size="sm" :disabled="busyId !== null" @click="ask(t, 'approve')">Approve</Button>
                                    <Button v-if="t.actions.receive" type="button" size="sm" :disabled="busyId !== null" @click="ask(t, 'receive')">Received</Button>
                                    <Button v-if="t.actions.reject" type="button" size="sm" variant="outline" class="bg-card" :disabled="busyId !== null" @click="ask(t, 'reject')">Cancel</Button>
                                </div>
                            </div>
                        </div>

                        <p v-if="transferTotal > transferList.length" class="text-xs text-[var(--h-muted)]">Menunjukkan {{ transferList.length }} terbaharu daripada {{ transferTotal }}.</p>

                        <!-- Halaman mudah: sebelum / seterusnya -->
                        <div v-if="transferLastPage > 1" class="flex items-center justify-end gap-2 pt-1">
                            <Button type="button" variant="outline" size="icon-sm" class="bg-card" aria-label="Halaman sebelum" :disabled="transferCurrentPage <= 1" @click="goToTransferPage(transferCurrentPage - 1)">
                                <ChevronLeft class="size-4" />
                            </Button>
                            <span class="text-sm tabular-nums text-[var(--h-muted)]">{{ transferCurrentPage }} / {{ transferLastPage }}</span>
                            <Button type="button" variant="outline" size="icon-sm" class="bg-card" aria-label="Halaman seterusnya" :disabled="transferCurrentPage >= transferLastPage" @click="goToTransferPage(transferCurrentPage + 1)">
                                <ChevronRight class="size-4" />
                            </Button>
                        </div>
                    </div>

                    <!-- Cadangan: transfer keluar, minta transfer, order -->
                    <div v-else role="tabpanel" class="flex flex-col gap-2">
                        <!-- Pintasan (gaya Restock Analysis): satu klik = Cadangan + susunan -->
                        <PresetChips :chips="PRESET_CHIPS" :active="data.preset" :disabled="loading" @select="selectPreset" />

                        <p v-if="data.rows.length === 0" class="rounded-md border border-dashed border-[var(--h-line)] px-4 py-6 text-center text-sm text-[var(--h-muted)]">
                            Tiada design yang perlu tindakan.
                        </p>

                        <div v-else class="flex flex-col rounded-md border border-[var(--h-line)]">
                            <div v-for="row in data.rows" :key="`${row.code}|${row.store}`" class="flex flex-wrap items-center gap-3 border-b border-[var(--h-line)] px-4 py-3 last:border-b-0">
                                <ImagePreview :src="row.image_url" :alt="row.code" class="size-12 shrink-0 rounded" />

                                <div class="min-w-0 flex-1 basis-56">
                                    <div class="flex flex-wrap items-center gap-2 text-sm text-[var(--h-fg)]">
                                        <span class="font-medium">{{ row.code }}</span>
                                        <span class="rounded bg-[var(--h-fill)] px-1.5 py-0.5 text-[10px] font-medium text-[var(--h-soft)]">{{ row.store }}</span>
                                        <span class="rounded px-1.5 py-0.5 text-[10px] font-medium" :class="VERDICT_CLASS[row.verdict] ?? 'bg-[var(--h-line)] text-[var(--h-soft)]'">{{ VERDICT_SHORT[row.verdict] ?? row.verdict }}</span>
                                    </div>
                                    <p v-if="row.name" class="text-xs leading-snug text-[var(--h-muted)]">{{ row.name }}<template v-if="row.category"> · {{ row.category }}</template></p>
                                    <p class="text-xs text-[var(--h-soft)]">
                                        Stok {{ row.stock }} / disyorkan {{ row.target_stock }}<template v-if="row.gap > 0"> · kurang {{ row.gap }}</template> · {{ summary(row) }}
                                    </p>
                                </div>

                                <!-- Butang bersaiz sama; setiap satu membuka sheet (StockActionSheet) dengan modnya -->
                                <div class="flex shrink-0 flex-wrap items-center justify-end gap-2">
                                    <StockActionSheet v-if="row.suggestion.kind === 'give' && row.can_transfer" mode="give" :row="row" :options="row.suggestion.options" @done="refresh" />
                                    <StockActionSheet v-if="row.suggestion.kind === 'transfer' && row.can_transfer" mode="request" :row="row" :options="row.suggestion.options" @done="refresh" />
                                    <StockActionSheet v-if="row.suggestion.kind === 'transfer' && !row.can_transfer && row.can_request" mode="demand" :row="row" @done="refresh" />
                                    <StockActionSheet v-if="(row.suggestion.also_order || row.suggestion.kind === 'order') && row.can_request" mode="order" :row="row" @done="refresh" />
                                    <StockActionSheet v-if="row.suggestion.kind === 'check' && row.can_request" mode="demand" :row="row" initial-remark="Semak dahulu - jualan perlahan" @done="refresh" />
                                </div>
                            </div>
                        </div>

                        <!-- Halaman mudah: sebelum / seterusnya -->
                        <div v-if="data.last_page > 1" class="flex items-center justify-end gap-2 pt-1">
                            <Button type="button" variant="outline" size="icon-sm" class="bg-card" aria-label="Halaman sebelum" :disabled="loading || data.page <= 1" @click="goTo(data.page - 1)">
                                <ChevronLeft class="size-4" />
                            </Button>
                            <span class="text-sm tabular-nums text-[var(--h-muted)]">{{ data.page }} / {{ data.last_page }}</span>
                            <Button type="button" variant="outline" size="icon-sm" class="bg-card" aria-label="Halaman seterusnya" :disabled="loading || data.page >= data.last_page" @click="goTo(data.page + 1)">
                                <ChevronRight class="size-4" />
                            </Button>
                        </div>
                    </div>
                </SpotlightCard>
            </BlurFade>
        </Deferred>

        <!-- Pengesahan pukal -->
        <AlertDialog v-model:open="bulkDialogOpen">
            <AlertDialogContent v-if="bulkPending">
                <AlertDialogHeader>
                    <AlertDialogTitle>{{ BULK[bulkPending].title }}</AlertDialogTitle>
                    <AlertDialogDescription>
                        <span class="block font-medium text-foreground">
                            {{ BULK[bulkPending].label }}: {{ bulkEligible[bulkPending].length }} transfer
                            <template v-if="selected.length > bulkEligible[bulkPending].length">({{ selected.length - bulkEligible[bulkPending].length }} lagi yang dipilih tidak layak dan dilangkau)</template>
                        </span>
                        <span class="mt-1 block">{{ BULK[bulkPending].describe }}</span>
                        <span class="mt-1 block max-h-32 overflow-y-auto text-xs">
                            {{ bulkEligible[bulkPending].map((t) => `${t.code} ${t.from}→${t.to}`).join(', ') }}
                        </span>
                    </AlertDialogDescription>
                </AlertDialogHeader>
                <AlertDialogFooter>
                    <AlertDialogCancel>Batal</AlertDialogCancel>
                    <AlertDialogAction :class="cn(BULK[bulkPending].destructive && buttonVariants({ variant: 'destructive' }))" @click="runBulk">
                        {{ BULK[bulkPending].confirm }}
                    </AlertDialogAction>
                </AlertDialogFooter>
            </AlertDialogContent>
        </AlertDialog>

        <!-- Pengesahan approve / received / reject -->
        <AlertDialog v-model:open="dialogOpen">
            <AlertDialogContent v-if="pending">
                <AlertDialogHeader>
                    <AlertDialogTitle>{{ ACTIONS[pending.action].title }}</AlertDialogTitle>
                    <AlertDialogDescription>{{ ACTIONS[pending.action].describe(pending.transfer) }}</AlertDialogDescription>
                </AlertDialogHeader>

                <!-- Butiran transfer supaya pengguna tahu tepat apa yang disahkan -->
                <div class="flex gap-3 rounded-md border border-border p-3">
                    <ImagePreview :src="pending.transfer.image_url" :alt="pending.transfer.code" class="size-16 shrink-0 rounded" />
                    <div class="flex min-w-0 flex-1 flex-col gap-2">
                        <div class="flex flex-col">
                            <span class="text-sm font-medium text-foreground">{{ pending.transfer.code }}</span>
                            <span v-if="pending.transfer.name" class="text-xs text-muted-foreground">{{ pending.transfer.name }}</span>
                        </div>
                        <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-xs">
                            <template v-if="pending.transfer.number">
                                <dt class="text-muted-foreground">No. transfer</dt>
                                <dd class="text-foreground">{{ pending.transfer.number }}</dd>
                            </template>
                            <dt class="text-muted-foreground">Laluan</dt>
                            <dd class="text-foreground">{{ pending.transfer.from }} → {{ pending.transfer.to }}</dd>
                            <dt class="text-muted-foreground">Kuantiti</dt>
                            <dd class="text-foreground">{{ pending.transfer.qty }} unit</dd>
                            <template v-if="pending.transfer.notes">
                                <dt class="text-muted-foreground">Nota</dt>
                                <dd class="text-foreground">{{ pending.transfer.notes }}</dd>
                            </template>
                            <template v-if="pending.transfer.requested_at">
                                <dt class="text-muted-foreground">Diminta</dt>
                                <dd class="text-foreground">
                                    {{ pending.transfer.requested_at }}<template v-if="pending.transfer.age_days !== null"> ({{ pending.transfer.age_days }} hari lepas)</template><template v-if="pending.transfer.requested_by"> oleh {{ pending.transfer.requested_by }}</template>
                                </dd>
                            </template>
                            <dt class="text-muted-foreground">Status m9os</dt>
                            <dd class="text-foreground">{{ pending.transfer.status ?? 'Tiada rekod' }} → <span class="font-medium">{{ STATUS_AFTER[pending.action] }}</span></dd>
                            <template v-if="pending.transfer.evidence?.label">
                                <dt class="text-muted-foreground">Bukti JEMiSys</dt>
                                <dd class="text-foreground">
                                    {{ pending.transfer.evidence.label }}
                                    <span v-if="evidenceBreakdown(pending.transfer).length > 0" class="text-muted-foreground">({{ evidenceBreakdown(pending.transfer).join(', ') }})</span>
                                </dd>
                            </template>
                        </dl>
                    </div>
                </div>

                <AlertDialogFooter>
                    <AlertDialogCancel>Batal</AlertDialogCancel>
                    <AlertDialogAction :class="cn(ACTIONS[pending.action].destructive && buttonVariants({ variant: 'destructive' }))" @click="confirmPending">
                        {{ ACTIONS[pending.action].confirm }}
                    </AlertDialogAction>
                </AlertDialogFooter>
            </AlertDialogContent>
        </AlertDialog>
    </section>
</template>
