import { onBeforeUnmount, onMounted, ref, type Ref } from 'vue';

/**
 * The picture in a window of its own, above other windows. Firefox has no way to ask for it, but a button of its own.
 * The browser refuses as long as there is no picture.
 */
export function usePictureInPicture(video: Ref<HTMLVideoElement | null>, onRefused: () => void) {
    const available = ref(false);
    const open = ref(false);

    const update = () => { open.value = document.pictureInPictureElement === video.value; };

    function close() {
        if (open.value) document.exitPictureInPicture().catch(() => {});
    }

    function toggle() {
        if (open.value) close();
        else video.value?.requestPictureInPicture().catch(onRefused);
    }

    onMounted(() => {
        available.value = document.pictureInPictureEnabled === true;
        video.value?.addEventListener('enterpictureinpicture', update);
        video.value?.addEventListener('leavepictureinpicture', update);
    });

    // Otherwise it keeps the last picture of a video that is gone.
    onBeforeUnmount(close);

    return { available, open, toggle, close };
}
