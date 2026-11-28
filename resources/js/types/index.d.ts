export interface User {
    id: number;
    first_name: string;
    last_name: string;
    name: string; // Computed from first_name + last_name
    email: string;
    email_verified_at?: string;
}

export type PageProps<
    T extends Record<string, unknown> = Record<string, unknown>,
> = T & {
    auth: {
        user: User;
    };
    flash: {
        success: string | null;
        error: string | null;
    };
    households: Array<{ id: number; name: string }>;
    gameInvites: GameInvite[];
};

/** Unread "you've been added to a game" notice (see HandleInertiaRequests). */
export interface GameInvite {
    id: string;
    game_name: string;
    household_name: string | null;
    added_by: string | null;
    /** Marks the notice read, then redirects to the game's score page. */
    url: string;
}
