<script setup lang="ts">
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/Scorekeeper/InputLabel.vue';
import { HIGHEST_DOUBLE, type DoublesOrder } from '@/dominoes';
import { computed } from 'vue';

/** Dominoes rules: which set is used and how rounds go through its doubles. */
defineProps<{
    idPrefix: string;
    hint?: string;
    highestError?: string;
    orderError?: string;
}>();

const highest = defineModel<number | null>('highest', { required: true });
const order = defineModel<DoublesOrder | null>('order', { required: true });

const orders = computed(() => {
    const top = highest.value ?? 0;
    return [
        {
            value: 'down' as const,
            label: 'Count down in order',
            hint: `Starts at double ${top}, ends at 0`,
        },
        {
            value: 'up' as const,
            label: 'Count up in order',
            hint: `Starts at double 0, ends at ${top}`,
        },
        {
            value: 'pick' as const,
            label: 'Pick each round',
            hint: 'The highest or lowest unused double at the table',
        },
    ];
});
</script>

<template>
    <div class="space-y-4">
        <div>
            <InputLabel
                :for="`${idPrefix}-highest-double`"
                value="Highest double in the set"
            />
            <select
                :id="`${idPrefix}-highest-double`"
                v-model.number="highest"
                class="mt-1 block w-full rounded-lg border-border-strong bg-surface-inset text-body focus:border-primary focus:ring-primary"
            >
                <option
                    v-for="n in HIGHEST_DOUBLE + 1"
                    :key="n - 1"
                    :value="n - 1"
                >
                    Double {{ n - 1 }} ({{ n }}
                    {{ n === 1 ? 'round' : 'rounds' }})
                </option>
            </select>
            <InputError class="mt-1" :message="highestError" />
        </div>
        <fieldset>
            <legend class="text-sm font-medium text-muted">
                Order of rounds
            </legend>
            <div class="mt-2 space-y-2">
                <label
                    v-for="o in orders"
                    :key="o.value"
                    class="flex cursor-pointer gap-3 rounded-lg border px-3 py-2"
                    :class="
                        order === o.value
                            ? 'border-primary bg-primary/10'
                            : 'border-border hover:border-muted'
                    "
                >
                    <input
                        v-model="order"
                        type="radio"
                        :name="`${idPrefix}-doubles-order`"
                        :value="o.value"
                        class="mt-1 border-border-strong bg-surface-inset text-primary focus:ring-primary"
                    />
                    <span>
                        <span class="block text-sm font-semibold text-body">{{
                            o.label
                        }}</span>
                        <span class="text-sm text-muted">{{ o.hint }}</span>
                    </span>
                </label>
            </div>
            <InputError class="mt-1" :message="orderError" />
        </fieldset>
        <p v-if="hint" class="text-xs text-muted">{{ hint }}</p>
    </div>
</template>
