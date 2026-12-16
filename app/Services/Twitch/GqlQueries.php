<?php

namespace App\Services\Twitch;

class GqlQueries
{
    private const STREAM_FIELDS = 'id title viewersCount language createdAt previewImageURL(width: 440, height: 248) freeformTags { name } game { id name } broadcaster { id login displayName profileImageURL(width: 300) broadcastSettings { isMature } }';

    public const SEARCH_CATEGORIES = 'query($query: String!, $first: Int) { searchCategories(query: $query, first: $first) { edges { node { id name boxArtURL(width: 52, height: 72) } } } }';

    public const CATEGORY_STREAMS = 'query($id: ID!, $first: Int, $after: Cursor) { game(id: $id) { id name streams(first: $first, after: $after, options: { sort: VIEWER_COUNT }) { pageInfo { hasNextPage } edges { cursor node { '.self::STREAM_FIELDS.' } } } } }';

    public const USERS_BY_LOGIN = 'query($logins: [String!]) { users(logins: $logins) { id login displayName profileImageURL(width: 300) stream { '.self::STREAM_FIELDS.' } } }';

    public const USERS_BY_ID = 'query($ids: [ID!]) { users(ids: $ids) { id login displayName profileImageURL(width: 300) } }';

    public const CHANNEL = 'query($login: String!) { user(login: $login) { id login displayName description profileImageURL(width: 300) followers { totalCount } lastBroadcast { startedAt title game { id name } } stream { '.self::STREAM_FIELDS.' } } }';

    public const BADGES = 'query($id: ID!) { badges { setID version title imageURL(size: DOUBLE) } user(id: $id) { broadcastBadges { setID version title imageURL(size: DOUBLE) } } }';

    public const PLAYBACK_TOKEN = 'query($login: String!) { streamPlaybackAccessToken(channelName: $login, params: { platform: "web", playerBackend: "mediaplayer", playerType: "site" }) { value signature } }';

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
