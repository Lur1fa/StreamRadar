<template>
    <div class="flex items-center gap-2 px-3 py-2 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-zinc-400 border-b border-gray-200 dark:border-zinc-800">
        <span class="flex-1 tabular-nums"><slot /></span>
        <slot name="actions" />
    </div>
</template>
