<template>
    <div class="flex min-h-11 items-center gap-1 pr-2 pl-3 text-sm font-semibold roomy:pl-4 text-on-surface short:min-h-9">
        <span class="min-w-0 flex-1 tabular-nums"><slot /></span>
        <slot name="actions" />
    </div>
</template>
