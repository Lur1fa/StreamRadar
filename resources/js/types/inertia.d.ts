import type { PageProps } from '@/types';

declare module '@inertiajs/core' {
    interface InertiaConfig {
        sharedPageProps: PageProps;
    }
}
