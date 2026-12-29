<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\Item;
use App\Models\User;
use App\Support\Addons;
use App\Support\Security\UrlGuard;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Volt\Volt;
use ReflectionMethod;
use ReflectionNamedType;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;
use Throwable;

/**
 * Somebody of another household calls every action of the pages, and every address of the app that
 * changes something, with the numbers of records that are not theirs. Not one row may change.
 */
class ForeignRecordsAreOutOfReachTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    /** Written along the way by whoever is signed in, or not data of a household. */
    private const IGNORED = ['migrations', 'sessions', 'cache', 'cache_locks', 'jobs', 'failed_jobs', 'job_batches', 'app_settings', 'security_events', 'api_tokens'];

    private User $owner;

    private Household $house;

    private User $stranger;

    private Household $elsewhere;

    /** @var array<string, array<int|string, string>> what belongs to the stranger */
    private array $strangers = [];

    /** @var array<string, list<int|string>> what the records of the stranger must not refer to */
    private array $others = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('secure');
        Notification::fake();
        Http::fake();
        UrlGuard::resolveUsing(fn (): array => ['93.184.216.34']);

        [$this->owner, $this->house] = $this->memberWithHousehold();
        [$this->stranger, $this->elsewhere] = $this->memberWithHousehold();
        $addons = array_fill_keys(array_keys(Addons::all()), true);
        $this->house->forceFill(['addons' => $addons])->save();
        $this->elsewhere->forceFill(['addons' => $addons])->save();
        $this->fillEverything($this->owner, $this->house);
        // Entries that belong to no table: what a search for "no table" would find.
        Item::factory()->count(3)->create(['household_id' => $this->house->id, 'created_by' => $this->owner->id, 'type' => Item::TYPE_NOTE, 'visibility' => 'shared', 'collection_id' => null]);
        $this->withSession(['auth.password_confirmed_at' => time()]);
    }

    protected function tearDown(): void
    {
        UrlGuard::resolveUsing(null);

        parent::tearDown();
    }

    /**
     * One record of every kind that has a factory.
     */
    private function fillEverything(User $user, Household $household): void
    {
        $this->actingAs($user);

        foreach (glob(app_path('Models/*.php')) ?: [] as $file) {
            $class = 'App\\Models\\'.basename($file, '.php');

            if (in_array($class, [User::class, Household::class], true) || ! is_subclass_of($class, Model::class) || ! in_array(HasFactory::class, class_uses_recursive($class), true)) {
                continue;
            }

            $table = (new $class)->getTable();
            $columns = Schema::getColumnListing($table);
            $known = array_intersect_key(['household_id' => $household->id, 'user_id' => $user->id, 'created_by' => $user->id, 'visibility' => 'shared'], array_flip($columns));

            foreach (Schema::getForeignKeys($table) as $key) {
                $id = in_array($key['foreign_table'], ['users', 'households'], true) || isset($known[$key['columns'][0]]) ? null : DB::table($key['foreign_table'])->when($this->others[$key['foreign_table']] ?? [], fn ($query, array $ids) => $query->whereNotIn('id', $ids))->max('id');
                $known += $id === null ? [] : [$key['columns'][0] => $id];
            }

            rescue(fn () => DB::transaction(fn () => $class::factory()->create($known)), report: false);
        }
    }

    /**
     * The rows of the owner's side, table by table.
     *
     * @return array<string, array<int|string, string>>
     */
    private function rows(): array
    {
        $rows = [];

        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if (in_array($table, self::IGNORED, true)) {
                continue;
            }

            $rows[$table] = DB::table($table)->get()->mapWithKeys(fn (object $row, int $index): array => [$row->id ?? md5((string) json_encode($row)) => (string) json_encode($row)])->all();
        }

        return $rows;
    }

    /**
     * What happened to the given rows.
     *
     * @param  array<string, array<int|string, string>>  $theirs
     * @return list<string>
     */
    private function changes(array $theirs): array
    {
        $found = [];

        foreach ($this->rows() as $table => $rows) {
            foreach ($theirs[$table] ?? [] as $id => $row) {
                if (($rows[$id] ?? null) !== $row) {
                    $found[] = $table.' '.$id.(isset($rows[$id]) ? ' changed' : ' deleted');
                }
            }
        }

        return $found;
    }

    /**
     * A page about one record opens with one of the stranger.
     *
     * @return array<string, int>
     */
    private function ownParameters(string $file): array
    {
        preg_match('/function mount\\(([^)]*)\\)/', (string) file_get_contents($file), $mount);
        preg_match_all('/(?:int|[A-Z]\\w+) \\$(\\w+)/', $mount[1] ?? '', $names);
        $own = [];

        foreach ($names[1] as $name) {
            $table = Str::plural(Str::snake((string) preg_replace('/Id$/', '', $name)));
            $id = array_key_last($this->strangers[match ($table) {
                'invites', 'members' => 'household_'.$table, 'comparisons' => 'quote_comparisons', 'groups' => 'expense_groups', 'estates' => 'real_estates', default => $table,
            }] ?? []);
            $own += $id === null ? [] : [$name => (int) $id];
        }

        return $own;
    }

    public function test_actions_of_the_pages_do_not_reach_the_records_of_others(): void
    {
        $theirs = $this->rows();
        unset($theirs['users'][$this->stranger->id], $theirs['households'][$this->elsewhere->id]);
        $this->others = array_map(array_keys(...), $theirs);
        $this->fillEverything($this->stranger, $this->elsewhere);
        $this->strangers = array_map(fn (array $rows, string $table): array => array_diff_key($rows, $theirs[$table] ?? []), $all = $this->rows(), array_keys($all));
        $this->strangers = array_combine(array_keys($all), $this->strangers);
        $ids = range(1, 4);
        $problems = [];
        $called = 0;

        foreach (glob(resource_path('views/livewire/{*,*/*}.blade.php'), GLOB_BRACE) ?: [] as $file) {
            $name = str_replace('/', '.', Str::between($file, 'views/livewire/', '.blade.php'));

            if (Str::startsWith($name, ['admin.', 'pages.auth.', 'profile.delete'])) {
                continue;
            }

            $this->actingAs($this->stranger);
            $own = $this->ownParameters($file);

            try {
                $instance = Volt::test($name, $own)->instance();
            } catch (Throwable) {
                continue; // Needs a record of its own to open.
            }

            foreach ($instance === null ? [] : get_class_methods($instance) as $method) {
                $action = new ReflectionMethod($instance, $method);
                $first = $action->getParameters()[0] ?? null;
                $type = $first?->getType();

                if (! $action->isPublic() || ! $type instanceof ReflectionNamedType || $type->getName() !== 'int' || ! str_contains((string) $action->getFileName(), 'views')) {
                    continue;
                }

                foreach ($ids as $id) {
                    $arguments = [$id];

                    foreach (array_slice($action->getParameters(), 1) as $parameter) {
                        if ($parameter->isOptional()) {
                            break;
                        }

                        $kind = $parameter->getType();
                        $arguments[] = match ($kind instanceof ReflectionNamedType ? $kind->getName() : '') {
                            'int' => $id, 'bool' => true, 'array' => [], 'float' => 1.0, default => '1',
                        };
                    }

                    try {
                        Volt::actingAs($this->stranger)->test($name, $own)->call($method, ...$arguments);
                    } catch (Throwable) {
                        // Refused, as it should be.
                    }

                    $called++;
                }
            }

            foreach ($this->changes($theirs) as $change) {
                $problems[] = $name.': '.$change;
            }
        }

        $this->assertGreaterThan(300, $called);
        $this->assertSame([], $problems);
    }

    public function test_the_app_does_not_reach_the_records_of_others(): void
    {
        $signIn = function (): void {
            $this->app['auth']->forgetGuards();
            $token = $this->postJson('/api/v1/auth/login', ['username' => $this->stranger->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token');
            $this->withToken($token)->postJson('/api/v1/auth/confirm-password', ['password' => 'password'])->assertOk();
        };
        $this->withoutMiddleware(ThrottleRequests::class);
        $signIn();
        $theirs = $this->rows();
        // Signing in is noted with the stranger, who is no part of this.
        unset($theirs['users'][$this->stranger->id]);
        $problems = [];
        [$called, $refused] = [0, 0];

        foreach (app('router')->getRoutes() as $route) {
            $method = array_values(array_intersect($route->methods(), ['PUT', 'POST', 'DELETE', 'PATCH']))[0] ?? null;

            if ($method === null || ! str_starts_with($route->uri(), 'api/v1/') || ! str_contains($route->uri(), '{') || str_contains($route->uri(), '{token}')) {
                continue;
            }

            foreach ([1, 2, 3] as $id) {
                $status = $this->json($method, '/'.preg_replace('/\{\w+\??\}/', (string) $id, $route->uri()), ['title' => 'x', 'name' => 'x', 'delta' => 1])->status();

                // Some addresses sign the phone out, for example the one that removes a device.
                if (in_array($status, [401, 423], true)) {
                    $refused++;
                    $signIn();
                }

                $called++;
            }

            foreach ($this->changes($theirs) as $change) {
                $problems[] = $method.' '.$route->uri().': '.$change;
            }
        }

        $this->assertGreaterThan(600, $called);
        $this->assertLessThan(60, $refused);
        $this->assertSame([], $problems);
    }
}
