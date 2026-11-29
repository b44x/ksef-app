import { usePage } from '@inertiajs/react';
import type { SharedProps } from '../types';

/** Whether the signed-in person may change things (an accountant may only look). */
export function useCanWrite(): boolean {
    return usePage<SharedProps>().props.auth.user?.role === 'owner';
}
