<script setup lang="ts">
import { HoverCard, HoverCardContent, HoverCardTrigger } from '@/components/ui/hover-card';

// Lencana kecil dgn hover card penerangan (tajuk, huraian dan petua) - utk lencana status & bukti JEMiSys pd "Tindakan Stok".
// Boleh difokus dgn papan kekunci (tabindex) supaya penerangan juga muncul tanpa tetikus.
defineProps<{
    text: string;
    badgeClass: string;
    hint: { title: string; body: string; tip?: string | null };
}>();
</script>

<template>
    <HoverCard :open-delay="150" :close-delay="80">
        <HoverCardTrigger as-child>
            <span
                tabindex="0"
                class="cursor-help rounded px-1.5 py-0.5 text-[10px] font-medium focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-[var(--h-gold)]"
                :class="badgeClass"
            >
                {{ text }}
            </span>
        </HoverCardTrigger>
        <HoverCardContent align="start" class="w-80 text-sm">
            <p class="font-medium">{{ hint.title }}</p>
            <p class="mt-1 text-xs leading-relaxed text-muted-foreground">{{ hint.body }}</p>
            <p v-if="hint.tip" class="mt-2 border-t pt-2 text-xs leading-relaxed text-muted-foreground">{{ hint.tip }}</p>
        </HoverCardContent>
    </HoverCard>
</template>
