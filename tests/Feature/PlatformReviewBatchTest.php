<?php

namespace Tests\Feature;

use App\Filament\Resources\PlatformResource\Pages\ListPlatforms;
use App\Filament\Resources\PlatformReviewResource\Pages\ListPlatformReviews;
use App\Jobs\GeneratePlatformReviewBatch;
use App\Models\AdminRole;
use App\Models\Platform;
use App\Models\PlatformReview;
use App\Models\PlatformReviewBatch;
use App\Models\User;
use App\Platforms\PlatformReviewBatches;
use App\SupportDesk\AiConfiguration;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class PlatformReviewBatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_automatic_reviews_respect_settings_and_only_publish_one_batch_per_platform_per_day(): void
    {
        [$operator, $platform, $service] = $this->fixture(result: ['items' => [
            ['display_name' => '219****', 'body' => 'Convém avaliar a reputação e a estabilidade antes de usar.'],
        ]]);
        $platform->forceFill(['active_query_revision' => 1])->save();
        Platform::create(['name' => 'Pending', 'promotion_url' => 'https://pending.example.test', 'rating' => 5]);
        Queue::fake();
        $this->artisan('platform-reviews:dispatch')->assertSuccessful();
        $this->assertDatabaseEmpty('platform_review_batches');

        $this->actingAs($operator, 'web');
        Livewire::test(\App\Filament\Resources\PlatformReviewBatchResource\Pages\ListPlatformReviewBatches::class)
            ->assertSee('评价配置')->callAction('review_settings', [
                'enabled' => true, 'min_quantity' => 1, 'max_quantity' => 1, 'requirements' => 'Prefira frases neutras.',
            ])->assertHasNoActionErrors();
        $this->artisan('platform-reviews:dispatch')->assertSuccessful();
        $this->artisan('platform-reviews:dispatch')->assertSuccessful();
        $batch = PlatformReviewBatch::query()->sole();
        $this->assertSame($platform->id, $batch->platform_id);
        $this->assertSame($operator->id, $batch->user_id);
        $this->assertNotNull($batch->automatic_date);
        $this->assertSame(1, $batch->quantity);
        $service->process($batch->id);
        $this->getJson('/api/v1/platforms/'.$platform->id.'/reviews')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.source', 'ai');
        Http::assertSent(fn ($request) => str_contains($request['messages'][1]['content'] ?? '', 'Prefira frases neutras.'));
        $this->travel(1)->day();
        $this->artisan('platform-reviews:dispatch')->assertSuccessful();
        $this->assertDatabaseCount('platform_review_batches', 2);
        Livewire::test(\App\Filament\Resources\PlatformReviewBatchResource\Pages\ListPlatformReviewBatches::class)
            ->callAction('review_settings', [
                'enabled' => false, 'min_quantity' => 1, 'max_quantity' => 5, 'requirements' => null,
            ])->assertHasNoActionErrors();
        $pending = PlatformReviewBatch::query()->latest('id')->firstOrFail();
        $service->process($pending->id);
        $this->assertSame('automatic_disabled', $pending->refresh()->failure_code);
        $this->assertDatabaseCount('platform_reviews', 1);
        $this->travel(1)->day();
        $this->artisan('platform-reviews:dispatch')->assertSuccessful();
        $this->assertDatabaseCount('platform_review_batches', 2);
    }

    public function test_review_moderator_can_remove_a_published_review_from_the_list_and_count(): void
    {
        [$operator, $platform, $service] = $this->fixture();
        $operator->roles()->attach(AdminRole::create(['name' => 'Review viewer', 'permissions' => ['platforms.view-reviews']]));
        $platform->forceFill(['active_query_revision' => 1])->save();
        $service->process($service->submit($platform, $operator, 10, (string) Str::uuid())->id);
        $review = PlatformReview::query()->latest('id')->firstOrFail();
        $delete = TestAction::make('delete')->table($review);

        $this->actingAs($operator, 'web');
        Livewire::test(ListPlatformReviews::class)->assertActionHidden($delete);
        $operator->roles()->attach(AdminRole::create(['name' => 'Review moderator', 'permissions' => ['platforms.moderate-reviews']]));
        Livewire::test(ListPlatformReviews::class)->assertActionVisible($delete)
            ->callAction($delete)->assertHasNoErrors()->assertCanNotSeeTableRecords([$review]);

        $this->assertSoftDeleted($review);
        $this->getJson('/api/v1/platforms/'.$platform->id.'/reviews')->assertOk()
            ->assertJsonCount(9, 'data')->assertJsonMissing(['id' => $review->id]);
        $this->getJson('/api/v1/platforms/'.$platform->id)->assertOk()
            ->assertJsonPath('data.review_count', 9)->assertJsonPath('data.rating', '4.8');
    }

    public function test_batches_append_once_and_publish_disclosed_reviews_without_ratings(): void
    {
        [$operator, $platform, $service] = $this->fixture();
        $token = (string) Str::uuid();
        $batch = $service->submit($platform, $operator, 10, $token);
        $this->assertSame($batch->id, $service->submit($platform, $operator, 10, $token)->id);
        $batch->forceFill([
            'status' => 'processing', 'attempts' => 1, 'lease_key' => (string) Str::uuid(), 'lease_until' => now()->addMinute(),
        ])->save();
        $service->process($batch->id);
        $this->assertDatabaseEmpty('platform_reviews');
        $this->travel(2)->minutes();
        $service->process($batch->id);
        $service->process($batch->id);
        $this->assertSame('succeeded', $batch->refresh()->status);
        $this->assertSame(2, $batch->attempts);
        $this->assertDatabaseCount('platform_reviews', 10);
        $this->getJson('/api/v1/platforms/'.$platform->id.'/reviews')->assertNotFound();

        $second = $service->submit($platform, $operator, 10, (string) Str::uuid());
        $service->process($second->id);
        $this->assertDatabaseCount('platform_reviews', 20);
        $platform->forceFill(['active_query_revision' => 1])->save();
        $names = PlatformReview::query()->where('platform_review_batch_id', $second->id)->pluck('display_name');
        $this->assertCount(10, $names->unique());
        foreach ($names as $name) {
            $this->assertMatchesRegularExpression('/\A119\*{4}[0-9]{4}\z/', $name);
        }
        $review = PlatformReview::query()->latest('id')->firstOrFail();
        $name = $review->display_name;
        $this->getJson('/api/v1/platforms/'.$platform->id.'/reviews')->assertOk()
            ->assertJsonPath('data.0.source', 'ai')->assertJsonPath('data.0.rating', null)
            ->assertJsonPath('data.0.display_name', $name)
            ->assertJsonPath('data.0.body', 'A reputação e a estabilidade merecem atenção. Variação 10.');
        $review->update(['display_name' => $name.' · AI 生成']);
        $this->getJson('/api/v1/platforms/'.$platform->id.'/reviews')->assertOk()
            ->assertJsonPath('data.0.display_name', $name)->assertJsonPath('data.0.source', 'ai');
        $this->getJson('/api/v1/platforms/'.$platform->id)->assertOk()->assertJsonPath('data.review_count', 20)
            ->assertJsonPath('data.member_review_count', 0)->assertJsonPath('data.rating', '4.8');
        Http::assertSentCount(3);
    }

    public function test_invalid_ai_reviews_fail_the_entire_batch(): void
    {
        [$operator, $platform, $service] = $this->fixture(result: ['items' => [
            ['display_name' => '11987654321', 'body' => 'A estabilidade merece atenção.'],
        ]]);
        $batch = $service->submit($platform, $operator, 1, (string) Str::uuid());
        $service->process($batch->id);
        $this->assertSame('failed', $batch->refresh()->status);
        $this->assertSame('invalid_reviews', $batch->failure_code);
        $this->assertDatabaseEmpty('platform_reviews');
    }

    public function test_an_operator_can_generate_one_review_for_a_platform_without_a_description(): void
    {
        [$operator, $platform, $service] = $this->fixture(result: ['items' => [
            ['display_name' => '219****', 'body' => 'Convém avaliar a reputação e a estabilidade antes de usar.'],
        ]]);
        $platform->forceFill(['description' => null])->save();
        $this->actingAs($operator, 'web');
        Livewire::test(ListPlatforms::class)->callAction(TestAction::make('generate_descriptions')->table($platform), ['quantity' => 1])
            ->assertHasNoActionErrors();

        $batch = PlatformReviewBatch::query()->sole();
        $service->process($batch->id);
        $this->assertSame('succeeded', $batch->refresh()->status);
        $this->assertDatabaseHas('platform_reviews', ['source' => 'ai', 'member_id' => null]);
        $this->assertMatchesRegularExpression('/\A219\*{4}[0-9]{4}\z/', PlatformReview::query()->sole()->display_name);
        $this->assertDatabaseCount('platform_reviews', 1);
    }

    public function test_panel_queues_the_batch_and_worker_catches_a_source_edit(): void
    {
        [$operator, $platform, $service] = $this->fixture();
        $this->actingAs($operator, 'web')->get('/admin/platform-review-batches')->assertOk();
        $action = TestAction::make('generate_descriptions')->table($platform);
        Livewire::test(ListPlatforms::class)->assertSee('生成评价')->callAction($action, ['quantity' => 31])
            ->assertHasActionErrors(['quantity']);
        Livewire::test(ListPlatforms::class)->callAction($action, ['quantity' => 10])
            ->assertHasNoActionErrors();
        $batch = PlatformReviewBatch::query()->sole();
        Queue::fake();
        $this->artisan('platform-reviews:dispatch')->assertSuccessful();
        Queue::assertPushed(GeneratePlatformReviewBatch::class, fn (GeneratePlatformReviewBatch $job): bool => $job->batchId === $batch->id);

        $platform->forceFill(['description' => 'Edited description.'])->save();
        (new GeneratePlatformReviewBatch($batch->id))->handle($service);
        $this->assertSame('source_changed', $batch->refresh()->failure_code);
        $this->assertDatabaseEmpty('platform_reviews');
        $this->get('/admin/platform-review-batches')->assertOk()->assertSee('生成期间平台资料发生变更');
    }

    private function fixture(?array $result = null): array
    {
        $staff = User::factory()->create();
        $staff->forceFill(['panel_enabled' => true])->save();
        $staff->roles()->attach(AdminRole::create(['name' => 'AI content', 'permissions' => [
            'platforms.view', 'platforms.generate-reviews', 'system.manage-ai',
        ]]));
        $platform = Platform::create([
            'name' => 'Test Platform', 'promotion_url' => 'https://example.test', 'rating' => '4.8',
            'description' => implode("\n", array_map(fn (int $number): string => 'Plataforma: documento público '.$number.'.', range(1, 20))),
        ]);
        Http::preventStrayRequests();
        $selection = json_encode($result ?? ['items' => array_map(fn (int $number): array => [
            'display_name' => '119****',
            'body' => 'A reputação e a estabilidade merecem atenção. Variação '.$number.'.',
        ], range(1, 10))], JSON_THROW_ON_ERROR);
        Http::fake(['https://api.deepseek.com/chat/completions' => Http::sequence()
            ->push($this->reply('OK'))->push($this->reply($selection))->push($this->reply($selection))]);
        app(AiConfiguration::class)->save(['model' => 'deepseek-flash', 'api_key' => 'test-only-key'], $staff);

        return [$staff, $platform, app(PlatformReviewBatches::class)];
    }

    private function reply(string $content): array
    {
        return ['choices' => [['finish_reason' => 'stop', 'message' => ['content' => $content]]]];
    }
}
