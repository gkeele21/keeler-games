<script setup lang="ts">
/**
 * Site-wide "you've been added to a game" toasts. Reads the shared
 * `gameInvites` prop (unread database notifications) and polls just that prop,
 * so someone already on the site sees the invite without refreshing.
 * Each toast stays until opened ("Go to game") or dismissed.
 */
import { computed } from 'vue';
import { Link, router, usePage, usePoll } from '@inertiajs/vue3';
import Button from '@/Components/Base/Button.vue';
import Icon from '@/Components/Base/Icon.vue';
import type { GameInvite } from '@/types';

const POLL_MS = 20_000;

const page = usePage();
const invites = computed(() => (page.props.gameInvites as GameInvite[] | undefined) ?? []);

// Only for signed-in visitors; usePoll pauses itself while the tab is hidden.
if (page.props.auth?.user) {
    usePoll(POLL_MS, { only: ['gameInvites'] });
}

const dismiss = (invite: GameInvite) => {
    router.post(route('notifications.dismiss', invite.id), {}, {
        only: ['gameInvites'],
        preserveScroll: true,
        preserveState: true,
    });
};
</script>

<template>
    <div
        v-if="invites.length"
        class="pointer-events-none fixed bottom-4 right-4 z-[9999] flex w-[calc(100%-2rem)] max-w-sm flex-col gap-3"
        aria-live="polite"
    >
        <transition-group
            enter-active-class="transition ease-out duration-300"
            enter-from-class="opacity-0 translate-y-2"
            enter-to-class="opacity-100 translate-y-0"
            leave-active-class="transition ease-in duration-200"
            leave-from-class="opacity-100"
            leave-to-class="opacity-0"
        >
            <div
                v-for="invite in invites"
                :key="invite.id"
                role="status"
                class="pointer-events-auto flex items-start gap-3 rounded-lg border border-primary/40 bg-surface-elevated px-4 py-3 shadow-lg"
            >
                <Icon name="dice" class="mt-0.5 text-primary" />
                <div class="min-w-0 flex-1">
                    <p class="text-sm font-semibold text-body">You've been added to a game</p>
                    <p class="mt-0.5 text-sm text-muted">
                        <template v-if="invite.added_by">{{ invite.added_by }} added you to </template>
                        <template v-else>You're playing </template>
                        <span class="font-medium text-body">{{ invite.game_name }}</span>
                        <template v-if="invite.household_name"> in {{ invite.household_name }}</template>.
                    </p>
                    <Link :href="invite.url" class="mt-2 inline-block">
                        <Button variant="primary" size="sm" icon="arrow-right">Go to game</Button>
                    </Link>
                </div>
                <button
                    type="button"
                    class="shrink-0 text-muted transition hover:text-body"
                    aria-label="Dismiss"
                    @click="dismiss(invite)"
                >
                    <Icon name="xmark" size="sm" />
                </button>
            </div>
        </transition-group>
    </div>
</template>
