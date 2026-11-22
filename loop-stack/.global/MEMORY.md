# Global Loop Memory
Shared across all loops in this project.
## Learnings
- [sursea-refactor-sanctum, task 1] When retrofitting Laravel Sanctum token abilities onto a session-authenticated Laravel app, preserve `sanctum_token` and `sanctum_token_id` in session refresh middleware and fall back to role-derived abilities when no token ID is present so existing `withSession()` feature tests pass alongside strict `PersonalAccessToken::can()` checks.
- [sursea-refactor-sanctum, task 3] When multiple controllers mutate denormalized capacity counters (seats/cargo) alongside child records and transaction mirrors, centralize state-predicate and delta helpers (`manifestOccupiesSeats()`, `adjustTripReservedSeats()`, `adjustTripCargoCount()`, `syncPassengerTransactionStatus()`) on the base controller and guard every cancel/delete path—especially promoted waitlist or already checked-in records—through the same occupancy predicate to prevent counter drift.
