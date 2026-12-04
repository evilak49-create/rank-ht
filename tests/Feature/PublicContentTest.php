<?php

namespace Tests\Feature;

use App\Content\Publishing;
use App\Filament\Resources\AnnouncementResource\Pages\ListAnnouncements;
use App\Filament\Resources\SiteBannerResource\Pages\ListSiteBanners;
use App\Models\AdminRole;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class PublicContentTest extends TestCase
{
    use RefreshDatabase;

    public function test_announcement_manager_only_releases_published_due_items(): void
    {
        $operator = User::factory()->create();
        $operator->forceFill(['panel_enabled' => true])->save();
        $operator->roles()->attach(AdminRole::create(['name' => '公告运营', 'permissions' => ['content.manage']]));
        $this->actingAs($operator, 'web')->get('/admin/announcements')->assertOk();
        Livewire::test(ListAnnouncements::class)
            ->callAction('create_article', ['title' => 'Aviso publicado', 'body_html' => '<p><strong>Veja as novidades</strong></p>'])
            ->assertHasNoActionErrors();
        $record = \App\Models\SiteArticle::query()->sole();
        $this->getJson('/api/v1/content/announcements/latest')->assertJsonPath('data', null);
        Livewire::test(ListAnnouncements::class)
            ->callAction(\Filament\Actions\Testing\TestAction::make('publish')->table($record))->assertHasNoActionErrors();
        app(Publishing::class)->article('announcement', null, [
            'title' => '历史定时公告', 'body' => '隐藏内容', 'published' => true, 'published_at' => now()->addDay(),
        ], $operator);
        $this->getJson('/api/v1/content/announcements/'.$record->id)->assertJsonPath('data.body_html', '<p><strong>Veja as novidades</strong></p>');

        $this->getJson('/api/v1/content/announcements/latest')->assertOk()->assertJsonPath('data.title', 'Aviso publicado');
        $this->getJson('/api/v1/content/announcements')->assertOk()->assertJsonCount(1, 'data');
        $this->get('/admin/help-articles')->assertOk();
        $this->get('/admin/site-banners')->assertOk();
    }

    public function test_chinese_article_is_translated_with_markup_and_images_preserved(): void
    {
        \App\Models\AiSetting::query()->findOrFail(1)->fill(['model' => 'deepseek-flash', 'api_key' => 'test-key'])->save();
        \Illuminate\Support\Facades\Http::fake([
            'api.deepseek.com/*' => \Illuminate\Support\Facades\Http::response(['choices' => [[
                'finish_reason' => 'stop',
                'message' => ['content' => json_encode([
                    'translations' => ['Como vincular?', 'Abra ', 'Detalhes', ' e confira.', 'Tela de cadastro'],
                ])],
            ]]]),
        ]);

        $operator = User::factory()->create(['panel_enabled' => true]);
        $operator->roles()->attach(AdminRole::create(['name' => 'Operador', 'permissions' => ['content.manage']]));
        $editor = app(\App\Content\SiteArticleEditor::class);
        $fields = [
            'title' => '如何绑定？',
            'body_html' => '<p>打开<a href="/#/platforms">详情</a>并核对。</p><img src="/uploads/images/aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa.png" alt="注册截图">',
            'published' => true,
        ];
        $article = $editor->save('help', null, $fields, $operator);
        $this->assertSame('Como vincular?', $article->title);
        $this->assertStringContainsString('<a href="/#/platforms">Detalhes</a>', $article->body_html);
        $this->assertStringContainsString('alt="Tela de cadastro"', $article->body_html);
        $this->assertStringContainsString('aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa.png', $article->body_html);
        $this->assertSame('如何绑定？', $article->translation_source['title']);
        $this->getJson('/api/v1/content/help/'.$article->id)->assertJsonMissingPath('data.translation_source');

        $editor->save('help', $article, $fields, $operator);
        \Illuminate\Support\Facades\Http::assertSentCount(1);

        \Illuminate\Support\Facades\Http::swap(new \Illuminate\Http\Client\Factory);
        \Illuminate\Support\Facades\Http::fake(['api.deepseek.com/*' => \Illuminate\Support\Facades\Http::response([], 503)]);
        try {
            $editor->save('help', $article->refresh(), array_replace($fields, ['title' => '修改标题']), $operator);
            $this->fail('A failed translation must not be published.');
        } catch (ValidationException) {
            $this->assertSame('Como vincular?', $article->fresh()->title);
            $this->assertSame('如何绑定？', $article->fresh()->translation_source['title']);
        }
    }

    public function test_banner_accepts_a_hash_route_and_rejects_external_navigation(): void
    {
        $operator = User::factory()->create(['panel_enabled' => true]);
        $operator->roles()->attach(AdminRole::create(['name' => '内容运营', 'permissions' => ['content.manage']]));
        $fields = ['name' => '活动', 'image_url' => 'https://assets.example.test/banner.png', 'active' => true, 'sort_order' => 1];
        app(Publishing::class)->banner(null, $fields + ['target_path' => '#/red-packets'], $operator);
        $this->getJson('/api/v1/content/banners')->assertOk()->assertJsonPath('data.0.target', '/red-packets');
        $this->expectException(ValidationException::class);
        app(Publishing::class)->banner(null, $fields + ['target_path' => '#//example.test'], $operator);
    }

    public function test_content_manager_can_delete_a_banner_from_the_list(): void
    {
        $operator = User::factory()->create(['panel_enabled' => true]);
        $operator->roles()->attach(AdminRole::create(['name' => 'Banner 运营', 'permissions' => ['content.manage']]));
        $fields = ['image_url' => 'https://assets.example.test/banner.png', 'active' => true, 'target_path' => '/'];
        $banner = app(Publishing::class)->banner(null, $fields + ['name' => '旧活动', 'sort_order' => 1], $operator);
        $other = app(Publishing::class)->banner(null, $fields + ['name' => '新活动', 'sort_order' => 2], $operator);

        $this->getJson('/api/v1/content/banners')->assertJsonCount(2, 'data');
        $this->actingAs(User::factory()->create(['panel_enabled' => true]), 'web')
            ->get('/admin/site-banners')->assertForbidden();
        $this->actingAs($operator, 'web');
        Livewire::test(ListSiteBanners::class)->callAction(TestAction::make('delete')->table($banner))->assertHasNoActionErrors();

        $this->assertModelMissing($banner);
        $this->getJson('/api/v1/content/banners')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $other->id);
    }

    public function test_public_content_hides_drafts_and_unpublished_banner_targets(): void
    {
        $operator = User::factory()->create();
        $operator->forceFill(['panel_enabled' => true])->save();
        $operator->roles()->attach(AdminRole::create(['name' => '内容运营', 'permissions' => ['content.manage']]));
        $publishing = app(Publishing::class);
        $draft = $publishing->article('help', null, [
            'title' => '草稿', 'body' => '隐藏内容', 'published' => false, 'sort_order' => 1,
        ], $operator);

        $publishing->banner(null, [
            'name' => '帮助链接', 'image_url' => 'https://assets.example.test/banner.png',
            'active' => true, 'sort_order' => 1, 'target_type' => 'help_article', 'target_id' => $draft->id,
        ], $operator);
        $this->getJson("/api/v1/content/help/{$draft->id}")->assertNotFound();
        $this->getJson('/api/v1/content/banners')->assertOk()->assertJsonCount(0, 'data');

        $publishing->article('help', $draft, [
            'title' => '公开教程', 'body' => '查看积分', 'published' => true, 'sort_order' => 1,
        ], $operator);
        $this->getJson('/api/v1/content/banners')->assertOk()->assertJsonPath('data.0.target', "/help/{$draft->id}");
        $this->getJson('/api/v1/content/help')->assertOk()->assertJsonPath('data.0.title', '公开教程');

        try {
            $publishing->banner(null, [
                'name' => '外部地址', 'image_url' => 'https://assets.example.test/banner.png',
                'active' => true, 'sort_order' => 1, 'target_type' => '//untrusted.test/',
            ], $operator);
            $this->fail('Expected an invalid internal target error.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('target_type', $error->errors());
        }
    }
}
