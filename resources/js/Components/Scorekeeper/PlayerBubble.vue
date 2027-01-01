<script setup lang="ts">
defineProps<{
    name: string;
    /** Place in the playing order, when it matters. */
    position?: number;
}>();

defineEmits<{ (e: 'remove'): void }>();
</script>

<template>
    <span
        class="inline-flex max-w-full items-center rounded-full border border-primary/45 bg-primary/15 pl-4 font-semibold text-body"
    >
        <span v-if="position" class="mr-2 text-sm tabular-nums text-primary">{{
            position
        }}</span>
        <span class="truncate">{{ name }}</span>
        <button
            type="button"
            class="grid h-10 w-10 shrink-0 place-items-center rounded-full text-muted hover:text-danger focus:outline-none focus-visible:ring-2 focus-visible:ring-primary"
            :aria-label="`Remove ${name}`"
            @click.stop="$emit('remove')"
        >
            <svg
                class="h-4 w-4"
                viewBox="0 0 20 20"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                stroke-linecap="round"
                aria-hidden="true"
            >
                <path d="M5 5l10 10M15 5L5 15" />
            </svg>
        </button>
    </span>
</template>
