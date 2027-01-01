<script setup lang="ts">
/** The double a round started with, drawn as a small domino. */
defineProps<{
    value: number;
    roundNumber: number;
    editable: boolean;
}>();

defineEmits<{ (e: 'edit'): void }>();
</script>

<template>
    <!-- w-9 matches the scorecard's fixed-width Rd column. -->
    <button
        type="button"
        class="mt-1 flex h-7 w-9 divide-x divide-border-strong rounded border border-border-strong bg-surface-overlay text-[11px] font-bold text-body enabled:hover:border-primary"
        :disabled="!editable"
        :title="editable ? 'Change this double' : undefined"
        :aria-label="`Round ${roundNumber}: double ${value}`"
        @click="$emit('edit')"
    >
        <span
            v-for="half in 2"
            :key="half"
            class="grid h-full flex-1 place-items-center"
            >{{ value }}</span
        >
    </button>
</template>
