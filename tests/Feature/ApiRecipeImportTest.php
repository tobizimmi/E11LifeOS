<?php

namespace Tests\Feature;

use Anthropic\Client as AnthropicClient;
use App\Models\Recipe;
use App\Models\User;
use App\Support\RecipeAi;
use App\Support\Security\UrlGuard;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use Psr\Http\Message\RequestInterface;
use Tests\Concerns\CreatesHouseholdMembers;
use Tests\TestCase;

/**
 * Recipe import for the mobile app.
 */
class ApiRecipeImportTest extends TestCase
{
    use CreatesHouseholdMembers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        UrlGuard::resolveUsing(fn (string $host): array => in_array($host, ['localhost', 'router.local'], true) ? ['127.0.0.1'] : ['93.184.216.34']); // Tests run without DNS.
    }

    protected function tearDown(): void
    {
        UrlGuard::resolveUsing(null);

        parent::tearDown();
    }

    /**
     * @return array<string, string>
     */
    private function headersFor(User $user): array
    {
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/v1/auth/login', ['username' => $user->email, 'password' => 'password', 'device_name' => 'iPhone'])->json('data.token');

        return ['Authorization' => 'Bearer '.$token];
    }

    public function test_a_link_is_imported_as_a_recipe(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $household->setAddon('recipes', true);
        $this->mock(RecipeAi::class, fn (MockInterface $ai) => $ai->shouldNotReceive('extractFromText'));
        $jsonLd = json_encode(['@context' => 'https://schema.org', '@type' => 'Recipe', 'name' => 'Käsespätzle', 'recipeYield' => '4', 'recipeIngredient' => ['500 g Mehl', '5 Eier'], 'recipeInstructions' => [['@type' => 'HowToStep', 'text' => 'Teig rühren.']]]);
        Http::fake(['rezepte.example/*' => Http::response('<html><head><script type="application/ld+json">'.$jsonLd.'</script></head><body></body></html>')]);

        $headers = $this->headersFor($user);
        $this->postJson('/api/v1/recipes/import', ['source' => 'link', 'url' => 'https://rezepte.example/kaese'], $headers)->assertCreated()->assertJsonPath('data.count', 1);

        $recipe = Recipe::where('household_id', $household->id)->firstOrFail();
        $this->assertSame('Käsespätzle', $recipe->title);
        $this->assertSame(4, $recipe->servings);
        $this->getJson('/api/v1/recipes', $headers)->assertOk()->assertJsonPath('data.0.title', 'Käsespätzle');
    }

    public function test_photos_are_read_in_full_size_and_every_ingredient_keeps_its_amount(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $household->setAddon('recipes', true);
        config(['services.anthropic.key' => 'test-key', 'services.anthropic.provider' => 'anthropic', 'services.anthropic.disabled_features' => '']);
        $row = fn (string $amount, string $unit, string $name, bool $isSection = false): array => compact('amount', 'unit', 'name', 'isSection');
        $answer = [
            'found' => true, 'title' => 'Zimtschnecken', 'description' => '', 'servings' => 15, 'prepTime' => 30, 'cookTime' => 35,
            'ingredients' => [
                $row('', '', 'Hefeteig', true), $row('21', 'g', 'Hefe (frisch)'), $row('0.5', 'TL', 'Salz'), $row('100', 'g', 'Butter (weich)'),
                $row('', '', 'Zimtfüllung', true), $row('130', 'g', 'Butter (weich)'), $row('', '', '2 TL Zimt'),
                $row('', '', 'Vanillafrosting', true), $row('0.5', '', 'Zitrone / Zitronen (Saft)'),
            ],
            'steps' => ['Teig kneten.', 'Aufrollen.'], 'nutrition' => ['calories' => 0, 'protein' => 0, 'carbs' => 0, 'fat' => 0, 'fiber' => 0],
            'hasIngredientList' => true, 'unclear' => ['70 g Puderzucker'],
        ];
        $sent = [];
        $transporter = new Client(['handler' => function (RequestInterface $request) use (&$sent, $answer) {
            $sent[] = json_decode((string) $request->getBody(), true);

            return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
                'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5', 'stop_reason' => 'end_turn', 'stop_sequence' => null,
                'content' => [['type' => 'text', 'text' => json_encode($answer), 'citations' => null]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
            ])));
        }]);
        $this->app->instance(RecipeAi::class, new RecipeAi(new AnthropicClient(apiKey: 'test-key', requestOptions: ['transporter' => $transporter])));

        $response = $this->postJson('/api/v1/recipes/import', ['source' => 'photo', 'photos' => [UploadedFile::fake()->image('seite1.jpg', 2576, 2109)]], $this->headersFor($user))->assertCreated();
        $this->assertStringContainsString('70 g Puderzucker', (string) $response->json('data.notice'));

        $this->assertSame('medium', $sent[0]['output_config']['effort']);
        $size = getimagesizefromstring((string) base64_decode($sent[0]['messages'][0]['content'][0]['source']['data']));
        $this->assertSame([2576, 2109], [$size[0], $size[1]]);

        $recipe = Recipe::sole();
        $this->assertSame(15, $recipe->servings);
        $this->assertSame(
            ['Hefeteig', '21 g Hefe (frisch)', '0.5 TL Salz', '100 g Butter (weich)', 'Zimtfüllung', '130 g Butter (weich)', '2 TL Zimt', 'Vanillafrosting', '0.5  Zitrone / Zitronen (Saft)'],
            array_map(fn (array $line): string => trim($line['amount'].' '.$line['unit'].' '.$line['name']), $recipe->scaledIngredients()),
        );
    }

    public function test_bad_input_and_failures_are_reported(): void
    {
        [$user, $household] = $this->memberWithHousehold();
        $household->setAddon('recipes', true);
        $headers = $this->headersFor($user);

        $this->postJson('/api/v1/recipes/import', ['source' => 'link', 'url' => 'nope'], $headers)->assertUnprocessable();
        $this->postJson('/api/v1/recipes/import', ['source' => 'text', 'text' => 'kurz'], $headers)->assertUnprocessable();

        Http::fake(['kaputt.example/*' => Http::response('', 500)]);
        $this->postJson('/api/v1/recipes/import', ['source' => 'link', 'url' => 'https://kaputt.example/x'], $headers)->assertUnprocessable()->assertJsonValidationErrors('source');
        $this->assertSame(0, Recipe::count());
    }
}
