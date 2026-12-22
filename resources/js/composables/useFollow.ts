import { router } from '@inertiajs/vue3';
import type { VisitOptions } from '@inertiajs/core';
import { confirmed } from '@/composables/useConfirm';

/** Following and unfollowing, the same wherever it is offered. Unfollowing asks first. */

export function followChannel(login: string, options: VisitOptions = {}) {
    router.post('/tracking/channels', { user_login: login }, { preserveScroll: true, ...options });
}

export async function unfollowChannel(login: string, name: string, options: VisitOptions = {}) {
    if (!await confirmed({ title: `Unfollow ${name}?`, message: 'It leaves Following, and alerts for it stop unless it streams in a category you follow.', confirmLabel: 'Unfollow' })) return;
    router.delete(`/tracking/channels/by-login/${encodeURIComponent(login)}`, { preserveScroll: true, ...options });
}

export function followCategory(category: { id: string; name: string; box_art_url: string | null }, options: VisitOptions = {}) {
    router.post('/tracking/categories', { twitch_id: category.id, name: category.name, box_art_url: category.box_art_url }, { preserveScroll: true, ...options });
}

/** `id` is the follow's own, not Twitch's. */
export async function unfollowCategory(id: number, name: string, options: VisitOptions = {}) {
    if (!await confirmed({ title: `Unfollow ${name}?`, message: 'Its streams and filters will be removed.', confirmLabel: 'Unfollow' })) return;
    router.delete(`/tracking/categories/${id}`, { preserveScroll: true, ...options });
}
