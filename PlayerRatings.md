# Player ratings and tiers

ELO ratings decide which tier (league) a user is in. They are separate from ladder points, which are earned per month and decide the rankings.

## Tables

- `user_ratings`: the ELO rating per user and ladder. Read-only for the Laravel app: `UserRating::save()` and `delete()` throw. Duplicate accounts use the rating of their primary account.
- `user_tiers`: the tier per user and ladder, and whether the user can play both tiers (`both_tiers`).
- `player_histories`: the tier a player had in each `ladder_history_id`.
- `player_ratings`: the old ratings per player, being phased out in favour of `user_ratings`.

A user without a rating on a ladder is treated as 1200.

## How a user's tier is set

1. Ladder admins set a tier 2 rating in the ladder's Quick Match rules (`tier2_rating`). A rating above it means tier 1; a rating equal to or below it means tier 2.
2. The first time a user's tier on a ladder is needed, it is calculated and saved in `user_tiers` (`User::getUserLadderTier()`). Known issue: it reads `$this->userRating`, which doesn't exist on `User`, so the first tier is always based on 1200 and not on the user's real rating.
3. After that, the saved tier is used. Nothing recalculates it automatically: the scheduled `update_player_ratings` command is disabled.
4. An admin can change the tier by hand, or let the user play both tiers, at `/admin/players/ratings`. That page lists the ratings but can't recalculate them.

If `tier2_rating` is 0 or lower, matchmaking ignores tiers on that ladder. Otherwise it only matches players in the same tier, unless the tier 1 player can play both tiers.
