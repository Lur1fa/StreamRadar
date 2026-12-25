import { onMounted, ref, type Ref } from 'vue';

/** The picture in a window of its own, above other windows. Firefox has no way to ask for it, but a button of its own. */
export function usePictureInPicture(video: Ref<HTMLVideoElement | null>) {
    const available = ref(false);
    const open = ref(false);

    const update = () => { open.value = document.pictureInPictureElement === video.value; };

    function close() {
        if (open.value) document.exitPictureInPicture().catch(() => {});
    }

    function toggle() {
        if (open.value) close();
        else video.value?.requestPictureInPicture().catch(() => {}); // nothing has loaded yet
    }

    onMounted(() => {
        available.value = document.pictureInPictureEnabled === true;
        video.value?.addEventListener('enterpictureinpicture', update);
        video.value?.addEventListener('leavepictureinpicture', update);
    });

    return { available, open, toggle, close };
}
