<?php

namespace App\Filament\Resources\PlatformReviewBatchResource\Pages;

use App\Filament\Resources\ActionForm;
use App\Filament\Resources\PlatformReviewBatchResource;
use App\Platforms\PlatformReviewBatches;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Arr;

class ListPlatformReviewBatches extends ListRecords
{
    protected static string $resource = PlatformReviewBatchResource::class;

    public function hydrate(): void
    {
        abort_unless(PlatformReviewBatchResource::canViewAny(), 403);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('review_settings')->label('评价配置')->authorize(PlatformReviewBatchResource::canViewAny(...))
                ->fillForm(fn (): array => Arr::except(app(PlatformReviewBatches::class)->settings(), ['configured_by']))
                ->schema([
                    Toggle::make('enabled')->label('自动评价')->required(),
                    TextInput::make('min_quantity')->label('每天每个平台最少评价数')->required()->integer()->minValue(1)->maxValue(5),
                    TextInput::make('max_quantity')->label('每天每个平台最多评价数')->required()->integer()->minValue(1)->maxValue(5),
                    Textarea::make('requirements')->label('评价要求')->rows(5)->maxLength(2000),
                ])->action(function (Action $action, array $data): void {
                    ActionForm::submit($action, fn () => app(PlatformReviewBatches::class)->saveSettings($data, Filament::auth()->user()));
                    Notification::make()->title('评价配置已保存')->success()->send();
                }),
        ];
    }
}
