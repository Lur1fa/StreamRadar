/** Channels, videos and clips: the player and chat lay out the page to its edges, and there is no room for a rail. */
export const isPlayerPage = (url: string) => /^\/(channel|videos|clip)\//.test(url);
