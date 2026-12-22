/** The login in what a person typed: a login, @login or a twitch.tv address (Twitch::loginFrom on the server). */
export function loginFrom(input: string): string {
    const text = input.trim();
    const address = /^(?:https?:\/\/)?(?:www\.|m\.)?twitch\.tv\/(\w+)/i.exec(text);
    return (address?.[1] ?? text).replace(/^@+/, '').toLowerCase();
}
