<?php

namespace Database\Factories;

use App\Models\AccountAgeStatus;
use App\Models\User;
use App\Models\UserConsent;
use App\Services\Legal\ConsentService;
use App\Services\Legal\LegalDocuments;
use App\Support\AppLocale;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * How the age standing of users made by this factory is set up. By default: an adult who has acknowledged the
     * current notices, so everything that exercised the AI coach before B3 still does. The states below change that for
     * one user. They are remembered per model in a WeakMap because Laravel copies the callbacks (not the factory's own
     * properties) from one factory instance to the next.
     *
     * @var \WeakMap<User, array{age: string, acknowledged: bool}>|null
     */
    private static ?\WeakMap $standing = null;

    private static function setStanding(User $user, array $change): void
    {
        self::$standing ??= new \WeakMap;
        self::$standing[$user] = $change + (self::$standing[$user] ?? ['age' => 'adult', 'acknowledged' => true]);
    }

    public function configure(): static
    {
        return $this->afterCreating(function (User $user) {
            $standing = (self::$standing[$user] ?? null) ?: ['age' => 'adult', 'acknowledged' => true];

            if ($standing['age'] !== 'none') {
                $user->ageStatus()->create([
                    'status' => $standing['age'],
                    'birth_year' => $standing['age'] === 'adult' ? now()->year - 30 : null,
                    'source' => $standing['age'] === 'adult' ? AccountAgeStatus::SOURCE_REGISTRATION : AccountAgeStatus::SOURCE_OPERATOR,
                    'confirmed_at' => now(),
                ]);
            }

            if ($standing['acknowledged']) {
                app(ConsentService::class)->accept($user, app(LegalDocuments::class)->keys(), AppLocale::DEFAULT, UserConsent::SOURCE_REGISTRATION);
            }
        });
    }

    /** An account that has never said how old its owner is (every account that existed before B3). */
    public function ageUnconfirmed(): static
    {
        return $this->afterMaking(fn (User $user) => self::setStanding($user, ['age' => 'none']));
    }

    public function restrictedMinor(): static
    {
        return $this->afterMaking(fn (User $user) => self::setStanding($user, ['age' => AccountAgeStatus::MINOR]));
    }

    public function supervisedChild(): static
    {
        return $this->afterMaking(fn (User $user) => self::setStanding($user, ['age' => AccountAgeStatus::SUPERVISED_CHILD]));
    }

    public function withoutAcknowledgements(): static
    {
        return $this->afterMaking(fn (User $user) => self::setStanding($user, ['acknowledged' => false]));
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }
}
