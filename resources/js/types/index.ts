import type { ColorScheme } from '@/composables/useColorScheme';
import type { Design } from '@/composables/useDesign';

export interface Category {
    id: number;
    twitch_id: string;
    name: string;
    box_art_url: string | null;
    is_active: boolean;
    notifications_enabled: boolean;
    use_global_filters: boolean;
    filter_source: string;
    min_viewers: number | null;
    min_avg_viewers: number | null;
    languages: string[] | null;
    keywords: TitleWord[] | null;
    tags: string[] | null;
    streams_count?: number;
    streams_sum_viewer_count?: number | null;
    created_at: string;
    updated_at: string;
}

/** The filters a category, tag filter or the account default applies. */
export interface StreamFilterSet {
    min_viewers?: number | null;
    min_avg_viewers?: number | null;
    languages?: string[] | null;
    keywords?: TitleWord[] | null;
}

export interface TagFilter extends StreamFilterSet {
    id: number;
    tag: string;
}

/** The account's default filters (Settings → Filters). */
export interface GlobalFilters {
    min_viewers: number;
    min_avg_viewers: number;
    languages: string[];
    keywords: TitleWord[];
}

/** A word to look for in stream titles. */
export interface TitlePhrase {
    text: string;
    /** Not inside a longer word. */
    whole_word: boolean;
    /** Capitals must match. */
    case: boolean;
    /** `text` is a regular expression. */
    regex?: boolean;
}

/** As it is stored: a plain string is found anywhere, whatever its capitals. */
export type TitleWord = string | TitlePhrase;

/** What keeps an alert rule quiet; any one entry is enough. */
export interface AlertExclusions {
    titles: TitlePhrase[];
    /** Twitch tags of the stream. */
    tags: string[];
    /** Channel logins. */
    channels: string[];
}

export interface AlertRule {
    id: number;
    name: string;
    streamer_login: string | null;
    category_id: number | null;
    category_ids: number[] | null;
    /** The rule's only category, unfollowed since: the rule is paused until its categories are chosen again. '' when its name isn't known. */
    lost_category: string | null;
    category_tags: string[] | null;
    category?: Category;
    match_mode: 'first_time' | 'always';
    min_viewers: number | null;
    min_avg_viewers: number | null;
    language: string | null;
    /** A plain string is found anywhere in the title, whatever its capitals. */
    keywords: TitleWord[] | null;
    exclude: Partial<AlertExclusions> | null;
    notify_email: boolean;
    notify_discord: boolean;
    notify_telegram: boolean;
    notify_webhook: boolean;
    notify_ntfy: boolean;
    notify_on_category_change: boolean;
    notify_on_stream_start: boolean;
    notification_template: AlertNotificationTemplate | LegacyAlertNotificationTemplate | null;
    is_active: boolean;
    latest_tracking: { triggered_at: string } | null;
    /** Streams only "don't alert if" kept the rule quiet about. */
    silenced_count: number;
    created_at: string;
}

export type AlertTemplateBlock =
    | { type: 'field'; field: AlertTemplateField }
    | { type: 'text'; value: string };

export type AlertTemplateField = 'streamer_name' | 'streamer_login' | 'title' | 'category' | 'viewers' | 'language' | 'url' | 'watch_url' | 'alert_names' | 'tags' | 'started_at';

/** A template field as the token picker shows it (AlertController::templateProps()). */
export interface AlertTemplateFieldInfo {
    label: string;
    description: string;
    /** The value for the sample stream the editor previews with. */
    sample: string;
}

export type AlertTemplateFields = Record<AlertTemplateField, AlertTemplateFieldInfo>;

export type AlertClickAction = 'stream' | 'none' | 'custom';
export type AlertAttachment = 'preview' | 'avatar' | 'box_art' | 'none';

/** An ntfy action button that opens a link. */
export interface AlertTemplateAction {
    label: AlertTemplateBlock[];
    url: AlertTemplateBlock[];
}

/** A rule's notification template (AlertTemplateValidator). */
export interface AlertNotificationTemplate {
    version: 2;
    /** null: the built-in message. */
    message: AlertTemplateBlock[] | null;
    click: AlertClickAction;
    click_url: AlertTemplateBlock[] | null;
    attachment: AlertAttachment;
    actions: AlertTemplateAction[];
}

/** A template stored before version 2: the message only. */
export interface LegacyAlertNotificationTemplate {
    version: 1;
    blocks: AlertTemplateBlock[];
}

/** The alert rule switch of a destination type: notify_ntfy, notify_email, … */
export type NotifyKey = `notify_${DestinationType}`;

/** The fields of the alert rule form (create and edit). */
export type AlertRuleFields = Record<NotifyKey, boolean> & {
    name: string;
    streamer_login: string;
    category_id: number | null;
    category_ids: number[];
    category_tags: string[];
    min_viewers: number | null;
    min_avg_viewers: number | null;
    language: string;
    keywords: TitlePhrase[];
    exclude: AlertExclusions;
    notify_on_category_change: boolean;
    notify_on_stream_start: boolean;
    notification_template: AlertNotificationTemplate | null;
};

export type AlertPresetPart = 'when' | 'only_if' | 'dont_alert' | 'send_to' | 'notification';

/** Alert rule settings kept under a name (App\Models\AlertPreset). */
export interface AlertPreset {
    id: number;
    name: string;
    /** The rule columns of each part the preset fills in. */
    parts: Partial<Record<AlertPresetPart, Partial<AlertRule>>>;
}

export interface HistoryEvent {
    id: number;
    type: string;
    stream_twitch_id: string | null;
    streamer_login: string | null;
    streamer_name: string | null;
    category_name: string | null;
    title: string | null;
    viewer_count: number | null;
    profile_image_url: string | null;
    metadata: Record<string, any> | null;
    created_at: string;
}

export interface BlacklistRule {
    id: number;
    type: 'channel' | 'keyword' | 'tag';
    value: string;
    twitch_user_id: string | null;
    profile_image_url: string | null;
    /** How a keyword is looked for in a title. */
    whole_word: boolean;
    case: boolean;
    regex: boolean;
    created_at: string;
}

export type Role = 'admin' | 'user';

export interface AuthUser {
    id: number;
    name: string;
    email: string;
    role: Role;
    is_admin: boolean;
    has_password: boolean;
    sso: boolean;
    disabled: boolean;
    last_login_at: string | null;
    created_at: string | null;
}

export interface Flash {
    success: string | null;
    error: string | null;
    /** The request that takes the action back, offered as Undo in the message. */
    undo?: { method: 'post' | 'delete'; url: string; data?: Record<string, string | boolean> } | null;
}

// A type alias (not an interface) so it satisfies Inertia's PageProps index-signature constraint.
export type PageProps = {
    auth: { user: AuthUser | null };
    flash: Flash;
    errors: Record<string, string>;
    /** Signed-in users only (shown in the account menu). */
    app?: { version: string; version_url: string | null; repository: string };
    /** Signed-in users only: display preferences (Settings → Display). */
    display?: { language: 'code' | 'flag'; flags?: Record<string, string>; color: ColorScheme; design: Design } | null;
    /** Signed-in users only: the account's chat and player options (App/Support/Preferences.php). */
    prefs?: Prefs;
};

/** Chat options; the server always sends every key, merged over its defaults. */
export interface ChatPrefs {
    font_size: number;
    line_spacing: 'compact' | 'default' | 'comfortable';
    separators: boolean;
    separator_color: string;
    alternating: boolean;
    alternating_color: string;
    hide_scrollbar: boolean;
    reverse: boolean;
    timestamps: 'hide' | 'show';
    timestamp_seconds: boolean;
    timestamp_format: 'locale' | '12' | '24';
    me_style: 'colored' | 'italic' | 'plain';
    localized_names: 'display' | 'both' | 'login';
    emote_spacing: number;
    emote_scale: number;
    /** Image format of 7TV emotes. */
    emote_format: 'webp' | 'avif';
    /** Stack zero-width emotes. */
    emote_effects: boolean;
    /** 7TV emotes that 7TV does not list: `hide` shows the name as text. */
    unlisted_emotes: 'show' | 'blur' | 'hide';
    badges_ffz: boolean;
    badges_chatterino: boolean;
    badges_7tv: boolean;
    /** 7TV name paints. */
    paints: boolean;
    /** Which part of "名前 (login)" is painted. */
    paint_name: 'localized' | 'login';
    paint_shadows: 'all' | 'one' | 'none';
    avatars_7tv: boolean;
    /** Twitch GIFs: as large as an emote, on their own line, or as their text. */
    gif_mode: 'emote' | 'full' | 'hidden';
    /** Hide Shared Chat messages from other channels. */
    hide_shared: boolean;
    shared_indicator: boolean;
    /** Names open a card with the user's details. */
    user_card: boolean;
    store_user_messages: boolean;
    /** Highlight the lines of the user whose card is open. */
    highlight_card_user: boolean;
    mod_log: boolean;
    phrase_hiding: boolean;
    preset_drops: boolean;
    preset_chaos: boolean;
    phrase_rules: PhraseRulePref[];
    deleted_style: 'delete' | 'hidden' | 'dimmed' | 'strikethrough' | 'keep';
    highlights: boolean;
    highlight_phrases: (Omit<PhraseRulePref, 'enabled'> & { color: string })[];
    highlight_badges: { badge: string; color: string }[];
    highlight_users: { login: string; color: string }[];
}

export interface PhraseRulePref {
    pattern: string;
    regex: boolean;
    case: boolean;
    whole_word: boolean;
    enabled: boolean;
}

/** What a click on the video does. */
export type ClickAction = 'none' | 'play' | 'mute' | 'theatre' | 'fullscreen';

/** Player options of the account (App\Support\Preferences, kind `player`). */
export interface PlayerPrefs {
    always_theatre: boolean;
    latency_readout: boolean;
    auto_restart: boolean;
    /** Seconds behind live before a restart. */
    restart_delay: number;
    start_time_tooltip: boolean;
    click_left: ClickAction;
    click_middle: ClickAction;
    click_right: ClickAction;
    wheel_volume: 'off' | 'on' | 'alt' | 'ctrl' | 'shift';
    /** Percent per wheel step. */
    volume_step: number;
    miniplayer: boolean;
    /** Split the playback bar of past broadcasts at their chapters. */
    chapters_on_bar: boolean;
    /** K, M, F, < and > control the player. */
    letter_shortcuts: boolean;
}

export interface Prefs {
    chat: ChatPrefs;
    player: PlayerPrefs;
}

export interface PaginatedData<T> {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    links: { url: string | null; label: string; active: boolean }[];
}

export type DestinationType = 'ntfy' | 'webhook' | 'email' | 'telegram' | 'discord';

/** A destination type as the server describes it (DestinationType::forBrowser()). */
export interface DestinationTypeInfo {
    value: DestinationType;
    label: string;
    /** The alert rule switch for this type, e.g. notify_ntfy. */
    flag: NotifyKey;
    defaultConfig: Record<string, any>;
}

/** An alert destination as the server sends it: secrets only as "is set" flags and masks. */
export interface NotificationDestination {
    id: number;
    name: string;
    type: DestinationType;
    enabled: boolean;
    config: Record<string, any>;
    secrets_set: Record<string, boolean>;
    secret_masks: Record<string, string>;
    missing: string[];
    updated_at: string | null;
    /** The last alert it did not get; null once one arrives again. */
    failure: { at: string; message: string } | null;
}

export interface ChannelStream {
    title: string;
    category: { id: string; name: string } | null;
    viewers: number;
    started_at: string | null;
    tags: string[];
    is_mature: boolean;
}

export interface Channel {
    id: string;
    login: string;
    display_name: string;
    description: string;
    profile_image_url: string | null;
    followers: number;
    stream: ChannelStream | null;
    last_broadcast: { started_at: string | null; title: string; category: string | null } | null;
}

/** A channel panel (image already behind the relay; text is the owner's, shown as plain text). */
export interface ChannelPanel {
    title: string | null;
    description: string | null;
    image_url: string | null;
    link_url: string | null;
}

/** A social link; `name` is lowercased by the server, `title` is the owner's own label. */
export interface ChannelSocial {
    name: string;
    title: string | null;
    url: string;
}

/** An upcoming schedule segment, sorted by start. */
export interface ScheduleSegment {
    start_at: string;
    end_at: string | null;
    title: string | null;
    category: string | null;
}

/** A planned stream in a list that mixes channels. */
export interface ChannelScheduleSegment extends ScheduleSegment {
    owner: VideoDetail['owner'];
}

/** The deferred About data of a channel; null when Twitch did not answer. */
export interface ChannelAboutData {
    description: string | null;
    panels: ChannelPanel[];
    socials: ChannelSocial[];
    schedule: ScheduleSegment[];
}

/** A past broadcast in a channel's Videos tab (thumbnail already behind the relay, still a `{width}x{height}` template). */
export interface VideoItem {
    id: string;
    title: string;
    length_seconds: number;
    views: number;
    published_at: string | null;
    type: string;
    thumbnail_url: string | null;
    category: { id: string; name: string } | null;
    /** How much of it the account watched, 0 to 1; null when not started. */
    progress?: number | null;
}

/** A past broadcast the account stopped in the middle of; `position` and `length` in seconds. */
export interface ContinueItem {
    video_id: string;
    position: number;
    length: number;
    title: string;
    channel_login: string;
    channel_name: string;
    thumbnail_url: string | null;
}

/** A video with its channel (images already behind the relay). */
export interface VideoDetail extends VideoItem {
    owner: { id: string; login: string; display_name: string; profile_image_url: string | null };
}

/** A clip on its own page. */
export interface ClipDetail extends ClipItem {
    broadcaster: ClipItem['broadcaster'] & { profile_image_url: string | null };
    /** Where it is in its past broadcast (seconds), for the chat; null when that is gone. */
    replay: { video_id: string; start: number } | null;
}

/** A clip (thumbnail already behind the relay, still a `{width}x{height}` template). */
export interface ClipItem {
    id: string;
    slug: string;
    title: string;
    views: number;
    duration_seconds: number;
    created_at: string | null;
    thumbnail_url: string | null;
    broadcaster: { login: string; display_name: string };
    curator: { login: string; display_name: string } | null;
    category: string | null;
}

export interface ChatBadge {
    set: string;
    version: string;
}

export interface ChatEmoteRange {
    id: string;
    start: number;
    end: number;
    url: string | null;
    /** The 2x image of a Twitch emote. */
    url2?: string | null;
}

/** A third-party badge; `key` starts with `ffz:`, `chatterino:` or `7tv:`. */
export interface ExtraBadge {
    key: string;
    title: string;
    url: string;
    color?: string;
}

export interface ChatMessage {
    type: 'message';
    channel: string;
    id: string;
    /** Twitch user id; empty when unknown. */
    user_id: string;
    login: string;
    name: string;
    color: string | null;
    badges: ChatBadge[];
    extra_badges: ExtraBadge[];
    /** Id of the 7TV name paint. */
    paint: string | null;
    /** Id of their personal 7TV emote set, when it has emotes. */
    emote_set?: string | null;
    text: string;
    action: boolean;
    emotes: ChatEmoteRange[];
    gifs: ChatEmoteRange[];
    /** The channel a Shared Chat message comes from, when it is another one. */
    source_room_id: string | null;
    reply: { login: string; text: string } | null;
    ts: number;
}

export interface ChatNotice {
    type: 'notice';
    channel: string;
    id: string;
    text: string;
    source_room_id: string | null;
    message: Omit<ChatMessage, 'type' | 'channel'> | null;
}

export type ChatEvent =
    | ChatMessage
    | ChatNotice
    | { type: 'delete'; channel: string; id: string; login: string; text: string; ts: number }
    /** `duration`: seconds of a timeout, null for a ban. */
    | { type: 'clear_user'; channel: string; login: string; duration: number | null; ts: number }
    | { type: 'clear_all'; channel: string; ts: number }
    /** New 7TV cosmetics of a user whose messages may already be shown. */
    | { type: 'cosmetics'; channel: string; user_id: string; badge: ExtraBadge | null; paint: string | null; emote_set: string | null }
    | {
          type: 'room_state';
          channel: string;
          slow?: number;
          subs_only?: boolean;
          emote_only?: boolean;
          followers_only?: number;
          r9k?: boolean;
      };

/** A third-party emote's images: 1x, 2x; `z` zero-width (drawn over the emote before it), `h` not listed on 7TV, `fx` effect flags for the emote before it. */
export interface EmoteEntry {
    u: string;
    u2: string | null;
    z?: true;
    h?: true;
    fx?: number;
}

/** A channel in a Shared Chat (GET /chat/rooms). */
export interface ChatRoom {
    login: string;
    display_name: string;
    avatar: string | null;
}

/** A 7TV name paint (GET /chat/paints); colors are #rrggbbaa. */
export interface Paint {
    function: 'LINEAR_GRADIENT' | 'RADIAL_GRADIENT' | 'URL';
    angle: number;
    shape: 'circle' | 'ellipse';
    repeat: boolean;
    stops: { at: number; color: string }[];
    image: string | null;
    color: string | null;
    shadows: { x: number; y: number; radius: number; color: string }[];
}

/** A chatter's account (GET /chat/user). */
export interface ChatUser {
    id: string;
    login: string;
    display_name: string;
    avatar: string | null;
    created_at: string | null;
}

export interface ChatBootstrap {
    channel_id: string;
    badges: Record<string, string>;
    emotes: Record<string, EmoteEntry>;
    recent: ChatEvent[];
}

export interface CategoryItem {
    id: string;
    name: string;
    slug: string;
    viewers: number;
    box_art_url: string | null;
}

export interface Paged<T> {
    items: T[];
    cursor: string | null;
}

/** A live stream in a browsing listing (images already behind the relay). */
export interface LiveStream {
    id: string;
    login: string;
    name: string;
    title: string;
    viewers: number;
    language: string | null;
    started_at: string | null;
    tags: string[];
    is_mature: boolean;
    category: string | null;
    thumbnail_url: string | null;
    profile_image_url: string | null;
}

/** A stream the radar keeps (Stream::toLiveStream()). */
export interface KeptStream extends LiveStream {
    box_art_url: string | null;
    category_followed: boolean;
    /** When the radar found it. */
    created_at: string | null;
}

export interface CategoryDetail extends CategoryItem {
    followers: number;
}

/** A channel in the search results. */
export interface ChannelResult {
    id: string;
    login: string;
    display_name: string;
    profile_image_url: string | null;
    live: boolean;
    viewers: number | null;
    category: string | null;
}

export interface SearchSection<T> extends Paged<T> {
    unavailable: boolean;
}

/** An offline channel on the Following page (avatar already behind the relay). */
export interface FollowingChannel {
    login: string;
    display_name: string;
    profile_image_url: string | null;
}

/** A followed channel on the Following > Channels tab (avatar already behind the relay). */
export interface FollowingChannelRow {
    id: number;
    login: string;
    display_name: string;
    profile_image_url: string | null;
    is_live: boolean;
}

/** What a stream list's filter bar can narrow by (StreamFilterBar). */
export interface StreamFilterValues {
    search?: string | null;
    tag?: string | null;
    languages?: string[];
    min_viewers?: string | null;
    hide_mature?: boolean;
    sort?: string;
}
