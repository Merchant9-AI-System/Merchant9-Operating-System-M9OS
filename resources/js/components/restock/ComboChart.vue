<script setup lang="ts">
import { CurveType, Position } from '@unovis/ts';
import { VisArea, VisAxis, VisCrosshair, VisGroupedBar, VisLine, VisScatter, VisTooltip, VisXYContainer } from '@unovis/vue';
import { computed } from 'vue';
import ChartContainer from '@/components/ui/chart/ChartContainer.vue';
import { tooltipHtml } from '@/lib/chart';
import type { ChartSeries } from '@/lib/chart';

// Carta gabungan dua paksi (Unovis): BAR (paksi kiri) + GARIS (paksi kanan). Unovis hanya mempunyai satu skala-y bagi setiap carta
// dan dua paksi-y dalam satu carta saling menggantikan, jadi dua carta dilapis tepat di atas satu sama lain: bar di bawah (paksi
// kiri) dan garis di atas (paksi kanan, skala sendiri). Kedua-duanya guna margin tetap & domain-x yang sama supaya sejajar.
// Carta atas menerima tetikus - tooltipnya menunjukkan kedua-dua nilai. Nilai garis null = jurang (tiada data hari itu).
type Row = Record<string, string | number | boolean | null>;

const props = withDefaults(
    defineProps<{
        data: Row[];
        xKey: string;
        bar: ChartSeries;
        // Bar kedua (cth. stok masuk) bersebelahan bar pertama pada paksi yang sama.
        bar2?: ChartSeries;
        // Pecahan bar2 (cth. jenis stok masuk) - hanya dipaparkan sebagai baris tambahan pada tooltip (nilai > 0).
        bar2Details?: ChartSeries[];
        line: ChartSeries;
        height?: number;
        // Satu paksi sahaja (bar & garis pada skala yang sama, bermula dari 0) - ganti dua paksi bebas.
        singleAxis?: boolean;
        // Garis dilukis sebagai AREA lembut (isian lutsinar + garis) di belakang bar.
        softArea?: boolean;
        // Baris data dgn estimateKey = true: siri `estimateSeries` ditandakan "(anggaran)" pada tooltip.
        estimateKey?: string;
        estimateSeries?: 'bar' | 'line';
    }>(),
    { height: 260, bar2: undefined, bar2Details: () => [], singleAxis: false, softArea: false, estimateKey: undefined, estimateSeries: 'line' },
);

const margin = computed(() => ({ top: 8, bottom: 24, left: props.singleAxis ? 60 : 48, right: props.singleAxis ? 8 : 56 }));

const labels = computed(() => props.data.map((row) => String(row[props.xKey])));
const x = (_: Row, index: number) => index;
const xDomain = computed<[number, number]>(() => [-0.5, props.data.length - 0.5]);

const barMax = computed(() => Math.max(...props.data.flatMap((row) => [Number(row[props.bar.key] ?? 0), props.bar2 ? Number(row[props.bar2.key] ?? 0) : 0]), 1));

// Julat garis (dengan sedikit ruang atas-bawah supaya garis tidak melekat pada tepi).
const lineDomain = computed<[number, number]>(() => {
    const values = props.data.map((row) => row[props.line.key]).filter((value): value is number => typeof value === 'number');

    if (values.length === 0) {
        return [0, 1];
    }

    const lo = Math.min(...values);
    const hi = Math.max(...values);
    const pad = (hi - lo || Math.abs(hi) || 1) * 0.1;

    return [lo >= 0 ? Math.max(lo - pad, 0) : lo - pad, hi + pad];
});

const barY = (row: Row) => Number(row[props.bar.key] ?? 0);
const bar2Y = (row: Row) => (props.bar2 ? Number(row[props.bar2.key] ?? 0) : 0);
const barYs = computed(() => (props.bar2 ? [barY, bar2Y] : [barY]));
const barColors = computed(() => (props.bar2 ? [props.bar.color, props.bar2.color] : [props.bar.color]));
const sharedMax = computed(() => Math.max(barMax.value, ...props.data.map((row) => (typeof row[props.line.key] === 'number' ? (row[props.line.key] as number) : 0))));
const barDomain = computed<[number, number]>(() => [0, props.singleAxis ? sharedMax.value : barMax.value]);
const activeLineDomain = computed<[number, number]>(() => (props.singleAxis ? [0, sharedMax.value] : lineDomain.value));

const lineY = (row: Row): number | undefined => (typeof row[props.line.key] === 'number' ? (row[props.line.key] as number) : undefined);

// Paling banyak ~8 label paksi mendatar supaya tak bertindih.
const tickValues = computed(() => {
    const step = Math.max(1, Math.ceil(props.data.length / 8));

    return props.data.map((_, index) => index).filter((index) => index % step === 0 || index === props.data.length - 1);
});
const xTick = (index: number | Date) => labels.value[Number(index)] ?? '';
const format = (value: number) => Math.round(value).toLocaleString('en-MY');
const tick = (value: number | Date) => format(Number(value));

const template = (row: Row) => {
    const lineValue = row[props.line.key];

    const estimated = props.estimateKey !== undefined && row[props.estimateKey] === true;
    const note = (series: 'bar' | 'line') => (estimated && props.estimateSeries === series ? ' (anggaran)' : '');

    return tooltipHtml(String(row[props.xKey]), [
        { label: props.bar.label + note('bar'), color: props.bar.color, value: format(Number(row[props.bar.key] ?? 0)) },
        ...(props.bar2 ? [{ label: props.bar2.label, color: props.bar2.color, value: format(Number(row[props.bar2.key] ?? 0)) }] : []),
        ...(props.bar2Details ?? []).filter((detail) => Number(row[detail.key] ?? 0) > 0).map((detail) => ({ label: `\u00A0\u00A0${detail.label}`, color: detail.color, value: format(Number(row[detail.key] ?? 0)) })),
        { label: props.line.label + note('line'), color: props.line.color, value: typeof lineValue === 'number' ? format(lineValue) : '-' },
    ]);
};
</script>

<template>
    <ChartContainer>
        <div class="relative" :style="{ height: height + 'px' }">
            <!-- Lapisan garis: di atas bar (menerima tetikus), atau di belakang bar bila softArea. -->
            <div class="absolute inset-0" :class="softArea ? 'z-0' : 'z-10'">
                <VisXYContainer :data="data" :height="height" :margin="margin" :auto-margin="false" :x-domain="xDomain" :y-domain="activeLineDomain">
                    <VisArea v-if="softArea" :x="x" :y="lineY" :color="line.color" :opacity="0.18" :curve-type="CurveType.MonotoneX" />
                    <VisLine :x="x" :y="lineY" :color="line.color" :curve-type="CurveType.MonotoneX" :line-width="2" />
                    <VisScatter v-if="!softArea" :x="x" :y="lineY" :color="line.color" :size="data.length > 45 ? 3 : 5" />
                    <VisAxis v-if="!singleAxis" type="y" :position="Position.Right" :num-ticks="4" :tick-format="tick" :grid-line="false" :domain-line="false" :tick-line="false" />
                    <template v-if="!softArea">
                        <VisCrosshair :template="template" :color="line.color" :x="x" :y="lineY" />
                        <VisTooltip />
                    </template>
                </VisXYContainer>
            </div>

            <div class="absolute inset-0" :class="softArea ? 'z-10' : 'z-0'">
                <VisXYContainer :data="data" :height="height" :margin="margin" :auto-margin="false" :x-domain="xDomain" :y-domain="barDomain">
                    <VisGroupedBar :x="x" :y="barYs" :color="barColors" :rounded-corners="2" :bar-padding="0.25" :group-padding="0.15" />
                    <VisAxis type="x" :tick-values="tickValues" :tick-format="xTick" :grid-line="false" :domain-line="false" :tick-line="false" />
                    <VisAxis type="y" :num-ticks="4" :tick-format="tick" :domain-line="false" :tick-line="false" />
                    <template v-if="softArea">
                        <VisCrosshair :template="template" :color="[...barColors, line.color]" :x="x" :y="[...barYs, lineY]" />
                        <VisTooltip />
                    </template>
                </VisXYContainer>
            </div>
        </div>

        <ul class="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-muted-foreground">
            <li class="flex items-center gap-1.5">
                <span class="size-2 rounded-sm" :style="{ background: bar.color }" aria-hidden="true" />
                {{ bar.label }}<template v-if="!singleAxis"> (paksi kiri)</template>
            </li>
            <li v-if="bar2" class="flex items-center gap-1.5">
                <span class="size-2 rounded-sm" :style="{ background: bar2.color }" aria-hidden="true" />
                {{ bar2.label }}<template v-if="!singleAxis"> (paksi kiri)</template>
            </li>
            <li class="flex items-center gap-1.5">
                <span class="size-2 rounded-full" :style="{ background: line.color }" aria-hidden="true" />
                {{ line.label }}<template v-if="!singleAxis"> (paksi kanan)</template>
            </li>
        </ul>
    </ChartContainer>
</template>
