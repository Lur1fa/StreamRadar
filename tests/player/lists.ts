import '../../resources/css/app.css';
import { createApp, defineComponent, h, type DefineComponent } from 'vue';
import { createInertiaApp, router, usePage } from '@inertiajs/vue3';
import LoadMore from '@/components/LoadMore.vue';
import UnavailableNotice from '@/components/UnavailableNotice.vue';
import { usePagedList } from '@/composables/usePagedList';
import { getJson } from '@/utils/getJson';
import type { Paged } from '@/types';

interface Item { id: string }

/** A list that grows, or the notice with "Retry" where the server has none. */
const ListPage = defineComponent({
    setup() {
        const page = usePage<{ list: Paged<Item> | null }>();
        const { items, loading, failed, done, loadMore } = usePagedList<Item>(() => page.props.list ?? { items: [], cursor: null }, (cursor) => getJson(`/more?cursor=${cursor}`));

        return () => h('main', page.props.list === null ? [h(UnavailableNotice, { onRetry: () => router.reload() })] : [
            h('a', { href: '#top' }, 'Top'),
            h('ul', items.value.map(({ id }) => h('li', { key: id }, h('a', { href: `#${id}` }, id)))),
            h(LoadMore, { loading: loading.value, failed: failed.value, done: done.value, onMore: loadMore }),
        ]);
    },
}) as DefineComponent;

const list = new URLSearchParams(location.search).has('unavailable') ? null : { items: [{ id: 'one' }, { id: 'two' }], cursor: '2' };

createInertiaApp({
    page: { component: 'ListPage', props: { errors: {}, list }, url: `/lists.html${location.search}`, version: null, flash: {}, rescuedProps: [], rememberedState: {} },
    resolve: () => ListPage,
    setup({ el, App, props, plugin }) {
        createApp({ render: () => h(App, props) }).use(plugin).mount(el!);
    },
});
