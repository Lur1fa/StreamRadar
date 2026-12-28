/** Classes the alert rule form's parts share. */
export const field = 'field';
export const select = 'field max-w-full font-medium';
export const checkbox = 'check';
export const note = 'text-sm text-on-surface-variant';
export const softButton = 'btn btn-text';
export const primaryButton = 'btn btn-filled';
export const pillButton = 'btn btn-tonal';
export const iconButton = 'icon-btn';
export const choice = (on: boolean) => ['chip state-layer cursor-pointer', on ? 'chip-on' : ''];
export const chipTones = {
    only: 'chip-on',
    red: 'chip-not',
};
export const chipButton = 'inline-flex h-6 w-6 items-center justify-center rounded-full transition-colors hover:bg-current/10';
