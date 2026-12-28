import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

/** Files that use the color roles of schemes.css only, so they don't need old-colors.css. */
const CONVERTED = [
    'components/AccountMenu.vue',
    'components/ConfirmModal.vue',
    'components/DialogFrame.vue',
    'components/EmptyState.vue',
    'components/FieldError.vue',
    'components/FlashMessage.vue',
    'components/FollowButton.vue',
    'components/FollowingTabs.vue',
    'components/FormDialog.vue',
    'components/KeywordField.vue',
    'components/LanguageBadge.vue',
    'components/LanguageSelect.vue',
    'components/LoadMore.vue',
    'components/LogoLink.vue',
    'components/LogoMark.vue',
    'components/MainNav.vue',
    'components/PageHeader.vue',
    'components/PlayerSlot.vue',
    'components/SaveBar.vue',
    'components/TabRow.vue',
    'components/TopBar.vue',
    'components/UnavailableNotice.vue',
    'components/alerts/ChipField.vue',
    'components/alerts/PhraseField.vue',
    'components/alerts/WordSwitches.vue',
    'components/alerts/styles.ts',
    'components/settings/ColorField.vue',
    'components/settings/ToggleSwitch.vue',
    'layouts/AppLayout.vue',
    'pages/Dashboard.vue',
];
const OLD = /-(?:gray|zinc|purple|indigo|red|green|emerald|amber|stone)-\d{2,3}\b|\bbg-white\b/g;

for (const file of CONVERTED) {
    test(`${file} uses the color roles`, () => {
        assert.deepEqual(readFileSync(new URL(file, import.meta.url), 'utf8').match(OLD) ?? [], []);
    });
}
