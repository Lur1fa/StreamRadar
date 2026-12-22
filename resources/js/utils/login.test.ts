import { test } from 'node:test';
import assert from 'node:assert/strict';
import { loginFrom } from './login.ts';

test('reads the login from what a person typed', () => {
    for (const typed of ['shroud', ' Shroud ', '@shroud', 'twitch.tv/shroud', 'https://www.twitch.tv/Shroud/videos', 'http://m.twitch.tv/shroud?x=1']) {
        assert.equal(loginFrom(typed), 'shroud', typed);
    }
});
