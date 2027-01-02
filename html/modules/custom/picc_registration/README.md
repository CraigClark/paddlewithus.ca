# PICC Registration

Program registration and swim tests for Petrie Island Canoe Club. Parents pick family members (participant profiles they already made) on a webform, and the module puts 1 Commerce order item per participant in their cart.

The full documentation is in the repo's `documentation/` folder. This README only says what's in the module and where to read more.

## Read this first

- [Activity architecture](../../../../documentation/technical/activity-architecture.md): the product, session and order model, the registration handler and its checks, family discounts, views, emails and hooks
- [Swim test architecture](../../../../documentation/technical/swim-test-architecture.md): swim status, the swim test and attestation handlers, the coach roster, the no-show review, cron
- [Activity deployment](../../../../documentation/technical/activity-deployment.md) and [swim test deployment](../../../../documentation/technical/swim-test-deployment.md)
- [Activity testing](../../../../documentation/technical/activity-testing.md) and [swim test testing](../../../../documentation/technical/swim-test-testing.md)

## What's in the module

- `src/Plugin/WebformHandler/`
  - `PiccRegistrationHandler`: program registration (webform `program_registration`, "Register for a program")
  - `PiccSwimTestRegistrationHandler`: swim test booking (webform `swim_test_registration`, "Book a swim test")
  - `BookingFormTrait`: shared by both. Shows what's being booked and closes the form before it's filled in when registration hasn't opened, the session has ended or it's full
  - `PiccSwimAttestationHandler`: swim attestation for participants who turn 15 or older this year
- `src/Form/SwimTestMarkForm.php`: the coach evaluation and no-show resolve dialogs
- `src/Plugin/views/field/`: `ParticipantSwimAction`, `ParticipantSwimStatusBadge`, `SwimTestAction`
- `src/Plugin/views/sort/EmptyLast.php`: the `picc_empty_last` sort, which puts empty values last. The program card blocks use it. Tested in `tests/src/Kernel/EmptyLastSortTest.php`.
- `src/Service/SessionAvailability.php` (`picc_registration.session_availability`): the one count of places left (committed stock minus places in every draft cart, the family's own included), used by the session cards, the form check and both handlers. It also counts the training groups that sprint sessions share: a group's spots minus its paid registrations and draft carts, in every session that uses it
- `src/Service/SwimExemptionApplier.php`: marks participants exempt for programs with "Skip swim requirement for this program" ticked
- `src/Routing/RouteSubscriber.php`
- `src/Drush/Commands/PiccRegistrationCommands.php`: the drush commands below
- `tests/src/Unit/PiccRegistrationStockTest.php`: unit test for the stock checks
- `tests/src/Unit/SwimTestEmailConfigTest.php`: checks the swim test confirmation email has the place and what to bring, in English and French
- `tests/src/Kernel/SessionAvailabilityTest.php`, `RegistrationOpensTest.php`, `SessionTitleTest.php` and `TrainingGroupsTest.php`: kernel tests for places left, the form check, the opening date, session titles and training groups. The run command is in [activity testing](../../../../documentation/technical/activity-testing.md#automated-tests)
- `picc_registration.module`: cron, the registration opening date, the programs page summary and age range sync, form alters, view alters and tokens
- `translations/fr.po`: French strings. See the project's translation notes before adding any.

## Cron

`picc_registration_cron()` runs 3 jobs:

- The annual swim status reset
- The no-show sweep for swim test slots that ended more than 8 hours ago
- Clearing cached program pages once their registration opening date has passed

## Drush commands

- `drush picc:cleanup-orphans` finds order items whose order no longer exists and deletes them through the entity API. Add `--dry-run` to list them without deleting. Product variations aren't touched.
- `drush picc:apply-swim-exemptions` applies the swim exemption to participants already registered in programs that skip the swim requirement. See the [user doc](../../../../documentation/user/activity-creating.md#skipping-the-swim-test).

## Logs

The handlers log to the `picc_registration` channel: `drush watchdog:show --type=picc_registration`.
