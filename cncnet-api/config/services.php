<?php

return [

	/*
	|--------------------------------------------------------------------------
	| Third Party Services
	|--------------------------------------------------------------------------
	|
	| This file is for storing the credentials for third party services such
	| as Stripe, Mailgun, Mandrill, and others. This file provides a sane
	| default location for this type of information, allowing packages
	| to have a conventional place to find your various credentials.
	|
	*/

	'mailgun' => [
		'domain' => '',
		'secret' => '',
	],

	'mandrill' => [
		'secret' => '',
	],

	'ses' => [
		'key' => '',
		'secret' => '',
		'region' => 'us-east-1',
	],

	'stripe' => [
		'model'  => 'App\Models\User',
		'secret' => '',
	],

	'sparkpost' => [
		'secret' => env('SPARKPOST_SECRET'),
	],

	'twitch' => [
		'client_id' => env('TWITCH_CLIENT_ID'),
		'client_secret' => env('TWITCH_CLIENT_SECRET'),
	],

	// Forum webhook for match reports. The URL is a secret: never log or store it.
	'discord_match_reports' => [
		'webhook_url' => env('DISCORD_MATCH_REPORTS_WEBHOOK_URL'),
		// The server the forum is in, for links to posted reports. Without it no link is shown.
		'server_id' => env('DISCORD_MATCH_REPORTS_SERVER_ID'),
		'tags' => [
			'disconnect_recon' => env('DISCORD_MATCH_REPORTS_TAG_DISCONNECT_RECON'),
			'three_s_game' => env('DISCORD_MATCH_REPORTS_TAG_THREE_S_GAME'),
			'stalemate' => env('DISCORD_MATCH_REPORTS_TAG_STALEMATE'),
			'bad_fps' => env('DISCORD_MATCH_REPORTS_TAG_BAD_FPS'),
			'griefing' => env('DISCORD_MATCH_REPORTS_TAG_GRIEFING'),
			'bug_abuse' => env('DISCORD_MATCH_REPORTS_TAG_BUG_ABUSE'),
			'chat_abuse' => env('DISCORD_MATCH_REPORTS_TAG_CHAT_ABUSE'),
			'others' => env('DISCORD_MATCH_REPORTS_TAG_OTHERS'),
			'technical_issues' => env('DISCORD_MATCH_REPORTS_TAG_TECHNICAL_ISSUES'),
		],
	],

	// Channel webhook for ra2-2v2 upsets. The URL is a secret: never log or store it.
	'discord_upsets' => [
		'webhook_url' => env('DISCORD_UPSETS_WEBHOOK_URL'),
	],
];
