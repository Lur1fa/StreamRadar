<script setup lang="ts">
/** How a menu or another small thing over the page opens and closes. What closes can no longer be used or read out. */
function retire(el: Element) {
    el.setAttribute('aria-hidden', 'true');
    (el as HTMLElement).inert = true;
}
</script>

<template>
    <Transition name="popup" @before-leave="retire"><slot /></Transition>
</template>
