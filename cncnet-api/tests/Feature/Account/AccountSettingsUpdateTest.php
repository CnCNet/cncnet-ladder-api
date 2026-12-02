<?php

namespace Tests\Feature\Account;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * POST /account/settings — partial update, validation-first, upload gates.
 */
class AccountSettingsUpdateTest extends TestCase
{
    use RefreshDatabase;
    use AccountTestHelpers;

    private const URL = '/account/settings';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
    }

    private function save(User $user, array $data, string $tab = 'profile')
    {
        return $this->actingAs($user)
            ->from(self::URL . '?tab=' . $tab)
            ->post(self::URL, $data);
    }

    // FR-020, FR-024
    public function test_only_present_fields_are_updated(): void
    {
        $user = $this->makeUser('Partial', null, ['twitch_profile' => 't', 'discord_profile' => 'd']);
        $this->makeSettings($user, ['is_anonymous' => true, 'match_ai' => true, 'skip_score_screen' => false]);

        $this->save($user, ['skip_score_screen' => '1'], 'quick-match')
            ->assertRedirect(self::URL . '?tab=quick-match')
            ->assertSessionHas('success', 'User settings updated!');

        $settings = $this->settingsOf($user);
        $this->assertTrue((bool) $settings->skip_score_screen);
        $this->assertTrue((bool) $settings->is_anonymous);
        $this->assertTrue((bool) $settings->match_ai);

        $user->refresh();
        $this->assertSame('t', $user->twitch_profile);
        $this->assertSame('d', $user->discord_profile);
    }

    // FR-021: hidden 0 alone -> false
    public function test_hidden_zero_alone_sets_false(): void
    {
        $user = $this->makeUser('Unchecked');
        $this->makeSettings($user, ['match_ai' => true]);

        // PHP keeps the last value of a repeated key, so an unchecked box sends only the hidden 0.
        $this->save($user, ['match_ai' => '0'], 'quick-match');

        $this->assertFalse((bool) $this->settingsOf($user)->match_ai);
    }

    // FR-021: hidden 0 followed by checkbox 1 -> true (last value wins)
    public function test_hidden_zero_then_checkbox_sets_true(): void
    {
        $user = $this->makeUser('Checked');
        $this->makeSettings($user, ['match_any_map' => false]);

        // A checked box sends "match_any_map=0&match_any_map=1"; PHP's body parsing keeps the last value.
        parse_str('match_any_map=0&match_any_map=1', $body);
        $this->assertSame(['match_any_map' => '1'], $body);

        $this->save($user, $body, 'quick-match');

        $this->assertTrue((bool) $this->settingsOf($user)->match_any_map);
    }

    // FR-021: Profile form save leaves Quick Match booleans alone
    public function test_absent_boolean_is_unchanged(): void
    {
        $user = $this->makeUser('Absent');
        $this->makeSettings($user, ['match_ai' => true, 'disabledPointFilter' => true]);

        $this->save($user, ['is_anonymous' => '0']);

        $settings = $this->settingsOf($user);
        $this->assertTrue((bool) $settings->match_ai);
        $this->assertTrue((bool) $settings->disabledPointFilter);
    }

    // FR-025
    public function test_upload_not_allowed_ignores_emoji_and_avatar_but_saves_other_fields(): void
    {
        $user = $this->makeUser('NoUpload', null, ['avatar_upload_allowed' => false, 'emoji' => json_encode('😀')]);
        $this->makeSettings($user, ['is_anonymous' => false]);

        $this->save($user, [
            'user_emoji' => '🔥',
            'is_anonymous' => '1',
            'avatar' => UploadedFile::fake()->image('a.png', 50, 50),
        ])->assertSessionHasNoErrors();

        $user->refresh();
        $this->assertSame(json_encode('😀'), $user->emoji);
        $this->assertNull($user->avatar_path);
        $this->assertTrue((bool) $this->settingsOf($user)->is_anonymous);
    }

    // FR-025: remove flags are also ignored when uploads are not allowed
    public function test_upload_not_allowed_ignores_remove_flags(): void
    {
        $user = $this->makeUser('NoUploadRemove', null, [
            'avatar_upload_allowed' => false,
            'emoji' => json_encode('😀'),
            'avatar_path' => 'avatars/1/x.png',
        ]);
        $this->makeSettings($user);

        $this->save($user, ['remove_emoji' => '1', 'removeAvatar' => '1']);

        $user->refresh();
        $this->assertSame(json_encode('😀'), $user->emoji);
        $this->assertSame('avatars/1/x.png', $user->avatar_path);
    }

    // FR-014, FR-026
    public function test_url_in_social_field_is_rejected_and_nothing_saved(): void
    {
        $user = $this->makeUser('Url', null, ['twitch_profile' => 'old', 'youtube_profile' => 'yt']);
        $this->makeSettings($user, ['is_anonymous' => false]);

        $this->save($user, [
            'twitch_profile' => 'https://twitch.tv/x',
            'youtube_profile' => 'newYt',
            'is_anonymous' => '1',
        ], 'social')
            ->assertRedirect(self::URL . '?tab=social')
            ->assertSessionHasErrors(['twitch_profile' => "URL's are not allowed, enter usernames only"])
            ->assertSessionHasInput('youtube_profile', 'newYt');

        $user->refresh();
        $this->assertSame('old', $user->twitch_profile);
        $this->assertSame('yt', $user->youtube_profile);
        $this->assertFalse((bool) $this->settingsOf($user)->is_anonymous);
    }

    public function test_social_tab_cannot_set_streams_on_youtube_flag(): void
    {
        $user = $this->makeUser('NoFlag', null, ['youtube_profile' => 'yt']);
        $this->makeSettings($user);
        $this->assertFalse((bool) $user->streams_on_youtube);

        $this->save($user, ['youtube_profile' => 'yt', 'streams_on_youtube' => '1'], 'social');

        $this->assertFalse((bool) $user->fresh()->streams_on_youtube);
    }

    // FR-015, FR-026
    public function test_discord_in_use_is_rejected_and_nothing_saved(): void
    {
        $this->makeUser('Other', null, ['discord_profile' => 'alpha']);
        $user = $this->makeUser('Me', null, ['twitch_profile' => 'oldTwitch']);
        $this->makeSettings($user, ['is_anonymous' => false]);

        $this->save($user, [
            'discord_profile' => 'alpha',
            'twitch_profile' => 'newTwitch',
            'is_anonymous' => '1',
        ], 'social')->assertSessionHasErrors([
            'discord_profile' => 'This discord profile is already being used by another user.',
        ]);

        $user->refresh();
        $this->assertNull($user->discord_profile);
        $this->assertSame('oldTwitch', $user->twitch_profile);
        $this->assertFalse((bool) $this->settingsOf($user)->is_anonymous);
    }

    // FR-015: empty Discord is never "in use"
    public function test_empty_discord_passes_when_others_also_empty(): void
    {
        $this->makeUser('OtherEmpty', null, ['discord_profile' => '']);
        $user = $this->makeUser('MeEmpty', null, ['discord_profile' => 'mine']);
        $this->makeSettings($user);

        $this->save($user, ['discord_profile' => '', 'twitch_profile' => 'tw'], 'social')
            ->assertSessionHasNoErrors();

        $user->refresh();
        $this->assertNull($user->discord_profile);
        $this->assertSame('tw', $user->twitch_profile);
    }

    // FR-015: keeping your own Discord passes
    public function test_keeping_own_discord_passes(): void
    {
        $user = $this->makeUser('Keep', null, ['discord_profile' => 'mine']);
        $this->makeSettings($user);

        $this->save($user, ['discord_profile' => 'mine'], 'social')->assertSessionHasNoErrors();

        $this->assertSame('mine', $user->fresh()->discord_profile);
    }

    // FR-010
    public function test_avatar_over_limit_is_rejected(): void
    {
        $user = $this->makeUser('Big');
        $this->makeSettings($user);

        $this->save($user, ['avatar' => UploadedFile::fake()->image('big.png', 300, 300)->size(2001)])
            ->assertSessionHasErrors('avatar');

        $this->assertNull($user->fresh()->avatar_path);
    }

    // FR-029
    public function test_valid_emoji_strings_are_saved(): void
    {
        $user = $this->makeUser('Emoji');
        $this->makeSettings($user);

        foreach (['🔥🚀👍', '👨‍👩‍👧'] as $emoji)
        {
            $this->save($user, ['user_emoji' => $emoji])->assertSessionHasNoErrors();
            $this->assertSame($emoji, $user->fresh()->getEmoji());
        }
    }

    // FR-029
    public function test_invalid_emoji_strings_are_rejected(): void
    {
        $user = $this->makeUser('BadEmoji', null, ['emoji' => json_encode('😀')]);
        $this->makeSettings($user);

        foreach (['🔥🔥🔥🔥', 'hello', '<b>', '🔥 🔥'] as $emoji)
        {
            $this->save($user, ['user_emoji' => $emoji])
                ->assertSessionHasErrors(['user_emoji' => 'Pick up to 3 emojis.']);
            $this->assertSame('😀', $user->fresh()->getEmoji(), "Emoji changed for input {$emoji}");
        }
    }

    // FR-028
    public function test_remove_emoji_wins_over_user_emoji(): void
    {
        $user = $this->makeUser('RemoveEmoji', null, ['emoji' => json_encode('😀')]);
        $this->makeSettings($user);

        $this->save($user, ['user_emoji' => '🔥', 'remove_emoji' => '1']);

        $this->assertNull($user->fresh()->emoji);
    }

    // FR-028: hidden 0 for remove_emoji must not remove
    public function test_remove_emoji_zero_does_not_remove(): void
    {
        $user = $this->makeUser('KeepEmoji', null, ['emoji' => json_encode('😀')]);
        $this->makeSettings($user);

        $this->save($user, ['remove_emoji' => '0', 'removeAvatar' => '0']);

        $this->assertSame('😀', $user->fresh()->getEmoji());
    }

    // FR-028
    public function test_png_avatar_is_resized_to_300(): void
    {
        $user = $this->makeUser('Png');
        $this->makeSettings($user);

        $this->save($user, ['avatar' => UploadedFile::fake()->image('a.png', 600, 600)])
            ->assertSessionHasNoErrors();

        $path = $user->fresh()->avatar_path;
        $this->assertMatchesRegularExpression('#^avatars/' . $user->id . '/[0-9a-f]{32}\.png$#', $path);
        Storage::assertExists($path);

        [$width, $height] = getimagesizefromstring(Storage::get($path));
        $this->assertSame([300, 300], [$width, $height]);
    }

    // FR-030
    public function test_gif_avatar_is_stored_through_storage_unchanged(): void
    {
        $user = $this->makeUser('Gif');
        $this->makeSettings($user);

        $gif = UploadedFile::fake()->image('anim.gif', 64, 64);
        $contents = file_get_contents($gif->getRealPath());

        $this->save($user, ['avatar' => $gif])->assertSessionHasNoErrors();

        $expected = 'avatars/' . $user->id . '/' . md5($contents) . '.gif';
        $this->assertSame($expected, $user->fresh()->avatar_path);
        Storage::assertExists($expected);
        $this->assertSame($contents, Storage::get($expected));
    }

    // FR-027
    public function test_save_creates_settings_row_when_missing(): void
    {
        $user = $this->makeUser('NoRow');
        $this->assertNull($this->settingsOf($user));

        $this->save($user, ['skip_score_screen' => '1'], 'quick-match');

        $settings = $this->settingsOf($user);
        $this->assertNotNull($settings);
        $this->assertTrue((bool) $settings->skip_score_screen);
        $this->assertTrue((bool) $settings->match_ai);
    }
}
