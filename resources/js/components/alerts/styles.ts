/** Classes the alert rule form's parts share. */
export const fieldBg = 'bg-gray-100';
export const field = `px-3 py-1.5 text-sm rounded-lg ${fieldBg} dark:bg-zinc-800 text-gray-900 dark:text-white placeholder:text-gray-500 dark:placeholder:text-zinc-400 outline-none focus:ring-2 focus:ring-purple-500`;
export const select = `${field} font-medium`;
export const checkbox = 'h-4 w-4 rounded accent-purple-600';
export const note = 'text-sm text-gray-600 dark:text-zinc-400';
export const softButton = 'px-4 py-2 text-sm font-medium text-gray-600 dark:text-zinc-400 rounded-lg hover:bg-gray-100 dark:hover:bg-zinc-800 transition-colors';
export const primaryButton = 'px-4 py-2 text-sm font-medium bg-purple-600 text-white rounded-lg hover:bg-purple-700 disabled:opacity-50 transition-colors';
export const pillButton = 'inline-flex items-center gap-1 rounded-full bg-gray-100 dark:bg-zinc-800 px-3 py-1.5 text-xs font-medium text-gray-700 dark:text-zinc-300 hover:bg-purple-50 hover:text-purple-700 dark:hover:bg-purple-500/10 dark:hover:text-purple-300 transition-colors';
export const iconButton = 'inline-flex h-9 w-9 items-center justify-center rounded-lg text-gray-500 dark:text-zinc-400 hover:text-gray-900 dark:hover:text-white hover:bg-gray-100 dark:hover:bg-zinc-800 transition-colors';
export const choice = (on: boolean) => ['inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium cursor-pointer transition-colors border has-focus-visible:ring-2 has-focus-visible:ring-purple-500',
    on ? 'bg-purple-50 dark:bg-purple-500/10 text-purple-700 dark:text-purple-300 border-purple-200 dark:border-purple-500/30' : 'bg-gray-100 dark:bg-zinc-800 text-gray-600 dark:text-zinc-400 border-transparent'];
export const chipTones = {
    amber: 'bg-amber-50 dark:bg-amber-500/10 text-amber-800 dark:text-amber-300',
    red: 'bg-red-50 dark:bg-red-500/10 text-red-700 dark:text-red-300',
};
export const chipButton = 'inline-flex h-6 w-6 items-center justify-center rounded transition-colors hover:bg-black/5 dark:hover:bg-white/10';
