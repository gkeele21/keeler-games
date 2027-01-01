<script lang="ts">
/** An invite that's been sent but not accepted or expired yet. */
export interface PendingInvite {
    /** Null for guests, who can see an invite is out but not manage it. */
    email: string | null;
    sent_at: string;
}
</script>

<script setup lang="ts">
import SecondaryButton from '@/Components/Scorekeeper/SecondaryButton.vue';
import TextInput from '@/Components/Scorekeeper/TextInput.vue';
import { useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps<{
    householdId: number;
    playerId: number;
    invite: PendingInvite | null;
}>();

const open = ref(false);
// Inline confirmation: the page-top flash can be scrolled out of view, so a
// successful send is confirmed right here next to the control.
const justSent = ref(false);
let sentTimer: ReturnType<typeof setTimeout> | null = null;
const form = useForm({
    email: '',
    player_id: props.playerId,
});

const sentOn = computed(() =>
    props.invite
        ? new Date(props.invite.sent_at).toLocaleDateString(undefined, {
              month: 'short',
              day: 'numeric',
          })
        : '',
);

const openForm = () => {
    form.reset('email');
    form.clearErrors();
    open.value = true;
};

const send = () => {
    form.post(
        route('scorekeeper.households.invites.store', props.householdId),
        {
            preserveScroll: true,
            onSuccess: () => {
                justSent.value = true;
                if (sentTimer) clearTimeout(sentTimer);
                sentTimer = setTimeout(() => (justSent.value = false), 5000);
                open.value = false;
                form.reset('email');
            },
        },
    );
};

const resend = () => {
    if (!props.invite?.email || form.processing) return;
    form.email = props.invite.email;
    send();
};
</script>

<!-- The form and the invite details take a line of their own, below the row's
     other buttons, on phones (rows that hold this control wrap). -->
<template>
    <form
        v-if="open"
        class="order-last flex w-full flex-wrap items-center justify-end gap-2 sm:order-none sm:w-auto"
        @submit.prevent="send"
    >
        <TextInput
            v-model="form.email"
            type="email"
            class="w-52 text-sm"
            placeholder="their@email.com"
            aria-label="Email address"
            required
        />
        <SecondaryButton type="submit" :disabled="form.processing"
            >Send</SecondaryButton
        >
        <button
            type="button"
            class="text-sm text-subtle hover:text-muted"
            @click="open = false"
        >
            Cancel
        </button>
        <span v-if="form.errors.email" class="text-xs text-danger">{{
            form.errors.email
        }}</span>
    </form>

    <!-- Invite already out -->
    <span v-else-if="invite" class="order-last flex w-full min-w-0 flex-col items-end text-sm sm:order-none sm:w-auto">
        <span class="flex flex-wrap items-center justify-end gap-x-3">
            <span class="text-muted">Invited</span>
            <template v-if="invite.email">
                <button
                    type="button"
                    class="font-medium text-primary hover:text-primary-hover disabled:opacity-40"
                    :disabled="form.processing"
                    @click="resend"
                >
                    {{ form.processing ? 'Sending…' : 'Resend' }}
                </button>
                <button
                    type="button"
                    class="font-medium text-primary hover:text-primary-hover"
                    @click="openForm"
                >
                    Change email
                </button>
            </template>
        </span>
        <span v-if="form.errors.email" class="text-xs text-danger">{{
            form.errors.email
        }}</span>
        <span
            v-else
            class="max-w-full break-all text-right text-xs"
            :class="justSent ? 'font-medium text-primary' : 'text-muted'"
            role="status"
        >
            <template v-if="justSent">✓ Sent to {{ invite.email }}</template>
            <template v-else-if="invite.email"
                >{{ invite.email }} · {{ sentOn }}</template
            >
            <template v-else>{{ sentOn }}</template>
        </span>
    </span>

    <button
        v-else
        type="button"
        class="text-sm font-medium text-primary hover:text-primary-hover"
        @click="openForm"
    >
        Invite
    </button>
</template>
