<?php

namespace App\Services\Twitch;

class GqlQueries
{
    private const STREAM_FIELDS = 'id title viewersCount language createdAt previewImageURL(width: 440, height: 248) freeformTags { name } game { id name } broadcaster { id login displayName profileImageURL(width: 300) broadcastSettings { isMature } }';

    public const SEARCH_CATEGORIES = 'query($query: String!, $first: Int) { searchCategories(query: $query, first: $first) { edges { node { id name boxArtURL(width: 52, height: 72) } } } }';

    public const CATEGORY_STREAMS = 'query($id: ID!, $first: Int) { game(id: $id) { id name streams(first: $first, options: { sort: VIEWER_COUNT }) { pageInfo { hasNextPage } edges { cursor node { '.self::STREAM_FIELDS.' } } } } }';

    public const USERS_BY_LOGIN = 'query($logins: [String!]) { users(logins: $logins) { id login displayName profileImageURL(width: 300) stream { '.self::STREAM_FIELDS.' } } }';

    public const USERS_BY_ID = 'query($ids: [ID!]) { users(ids: $ids) { id login displayName profileImageURL(width: 300) } }';

    public const USER_CARD = 'query($login: String!) { user(login: $login) { id login displayName profileImageURL(width: 150) createdAt } }';

    public const CHANNEL = 'query($login: String!) { user(login: $login) { id login displayName description profileImageURL(width: 300) followers { totalCount } lastBroadcast { startedAt title game { id name } } stream { '.self::STREAM_FIELDS.' } } }';

    /** `segmentList` starts with the stream planned for now. The `segments` field next to it knows only the current week and ends on Saturday. */
    private const SCHEDULE_FIELDS = 'interruption { startAt endAt } segmentList(first: 30) { edges { node { startAt endAt title isCancelled categories { name } } } }';

    /** Extension panels answer only their __typename. */
    public const CHANNEL_ABOUT = 'query($login: String!) { user(login: $login) { description panels { __typename ... on DefaultPanel { title description imageURL linkURL } } channel { socialMedias { name title url } schedule { '.self::SCHEDULE_FIELDS.' } } } }';

    public const BADGES = 'query($id: ID!) { badges { setID version title imageURL(size: DOUBLE) } user(id: $id) { broadcastBadges { setID version title imageURL(size: DOUBLE) } } }';

    public const PLAYBACK_TOKEN = 'query($login: String!, $playerType: String!, $platform: String!) { streamPlaybackAccessToken(channelName: $login, params: { platform: $platform, playerBackend: "mediaplayer", playerType: $playerType }) { value signature } }';

    public const TOP_CATEGORIES = 'query($first: Int) { games(first: $first, options: { sort: VIEWER_COUNT }) { pageInfo { hasNextPage } edges { cursor node { id name slug displayName viewersCount boxArtURL(width: 144, height: 192) } } } }';

    public const CATEGORY_BY_SLUG = 'query($slug: String!) { game(slug: $slug) { id name slug displayName viewersCount followersCount boxArtURL(width: 144, height: 192) } }';

    public const CATEGORY_BY_NAME = 'query($name: String!) { game(name: $name) { id name slug displayName viewersCount followersCount boxArtURL(width: 144, height: 192) } }';

    public const CATEGORY_STREAMS_FILTERED = 'query($id: ID!, $first: Int, $languages: [Language!], $tags: [String!]) { game(id: $id) { streams(first: $first, options: { sort: VIEWER_COUNT, broadcasterLanguages: $languages, freeformTags: $tags }) { pageInfo { hasNextPage } edges { cursor node { '.self::STREAM_FIELDS.' } } } } }';

    private const VIDEO_FIELDS = 'id title lengthSeconds viewCount publishedAt broadcastType previewThumbnailURL(width: 320, height: 180) game { id name }';

    private const CLIP_FIELDS = 'id slug title viewCount durationSeconds createdAt thumbnailURL broadcaster { login displayName } curator { login displayName } game { name }';

    public const CHANNEL_VIDEOS = 'query($login: String!, $first: Int, $type: BroadcastType, $sort: VideoSort) { user(login: $login) { videos(first: $first, type: $type, sort: $sort) { pageInfo { hasNextPage } edges { cursor node { '.self::VIDEO_FIELDS.' } } } } }';

    /** The newest videos of several channels at once; `status` tells a recording that is still running. */
    public const USERS_VIDEOS = 'query($logins: [String!], $first: Int, $type: BroadcastType) { users(logins: $logins) { id login displayName profileImageURL(width: 300) videos(first: $first, type: $type, sort: TIME) { edges { node { '.self::VIDEO_FIELDS.' status } } } } }';

    public const CHANNEL_CLIPS = 'query($login: String!, $first: Int, $period: ClipsPeriod) { user(login: $login) { clips(first: $first, criteria: { period: $period, sort: VIEWS_DESC }) { pageInfo { hasNextPage } edges { cursor node { '.self::CLIP_FIELDS.' } } } } }';

    /** The most viewed clips of several channels at once. */
    public const USERS_CLIPS = 'query($logins: [String!], $first: Int, $period: ClipsPeriod) { users(logins: $logins) { clips(first: $first, criteria: { period: $period, sort: VIEWS_DESC }) { edges { node { '.self::CLIP_FIELDS.' } } } } }';

    /** The planned streams of several channels at once. */
    public const USERS_SCHEDULE = 'query($logins: [String!]) { users(logins: $logins) { id login displayName profileImageURL(width: 300) channel { schedule { '.self::SCHEDULE_FIELDS.' } } } }';

    public const CATEGORY_CLIPS = 'query($id: ID!, $first: Int, $period: ClipsPeriod) { game(id: $id) { clips(first: $first, criteria: { period: $period }) { pageInfo { hasNextPage } edges { cursor node { '.self::CLIP_FIELDS.' } } } } }';

    public const VIDEO = 'query($id: ID!) { video(id: $id) { '.self::VIDEO_FIELDS.' status owner { id login displayName profileImageURL(width: 300) } } }';

    /** What the player shows on a video's seek bar. */
    public const VIDEO_EXTRAS = 'query($id: ID!) { video(id: $id) { status seekPreviewsURL moments(first: 50, momentRequestType: VIDEO_CHAPTER_MARKERS) { edges { node { description positionMilliseconds details { ... on GameChangeMomentDetails { game { displayName } } } } } } muteInfo { mutedSegmentConnection { nodes { offset duration } } } } }';

    /** The recording Twitch makes of the running stream; null when the channel keeps none. */
    public const LIVE_RECORDING = 'query($login: String!) { user(login: $login) { stream { createdAt archiveVideo { id } } } }';

    public const VIDEO_TOKEN = 'query($id: ID!) { videoPlaybackAccessToken(id: $id, params: { platform: "web", playerBackend: "mediaplayer", playerType: "site" }) { value signature } }';

    public const CLIP = 'query($slug: ID!) { clip(slug: $slug) { '.self::CLIP_FIELDS.' broadcaster { profileImageURL(width: 300) } video { id } videoOffsetSeconds playbackAccessToken(params: { platform: "web", playerBackend: "mediaplayer", playerType: "site" }) { value signature } videoQualities { quality frameRate sourceURL } } }';

    public const VIDEO_COMMENTS = 'query($id: ID!, $offset: Int) { video(id: $id) { comments(contentOffsetSeconds: $offset) { edges { node { id contentOffsetSeconds commenter { id login displayName } message { fragments { text emote { emoteID } } userBadges { setID version } userColor } } } pageInfo { hasNextPage } } } }';

    public const SEARCH_USERS = 'query($q: String!, $first: Int) { searchUsers(userQuery: $q, first: $first) { edges { node { id login displayName profileImageURL(width: 70) stream { id viewersCount game { name } } } } } }';

    public const SEARCH_GAMES = 'query($q: String!, $first: Int) { searchCategories(query: $q, first: $first) { edges { node { id name slug viewersCount boxArtURL(width: 144, height: 192) } } } }';

    public const TOP_STREAMS = 'query($first: Int) { streams(first: $first) { edges { node { '.self::STREAM_FIELDS.' } } } }';

    /** Top streams narrowed by broadcaster language and/or tag (Browse › Live with a filter). */
    public const TOP_STREAMS_FILTERED = 'query($first: Int, $languages: [Language!], $tags: [String!]) { streams(first: $first, options: { broadcasterLanguages: $languages, freeformTags: $tags }) { edges { node { '.self::STREAM_FIELDS.' } } } }';

    public const SEARCH_STREAMS = 'query($q: String!, $first: Int) { searchStreams(userQuery: $q, first: $first) { edges { node { '.self::STREAM_FIELDS.' } } } }';

    /** One query fetching several categories by id, aliased c0 … c{n-1}. */
    public static function categoriesById(int $count): string
    {
        $vars = [];
        $fields = [];
        for ($i = 0; $i < $count; $i++) {
            $vars[] = "\$id{$i}: ID!";
            $fields[] = "c{$i}: game(id: \$id{$i}) { id name boxArtURL(width: 52, height: 72) }";
        }

        return 'query('.implode(', ', $vars).') { '.implode(' ', $fields).' }';
    }
}
