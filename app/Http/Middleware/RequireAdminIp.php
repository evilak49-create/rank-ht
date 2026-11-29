<?php

namespace App\Http\Middleware;

use App\Auth\AdminIpAccess;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Livewire\Mechanisms\HandleRequests\EndpointResolver;

class RequireAdminIp
{
    public function __construct(private readonly AdminIpAccess $access) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $livewire = ltrim(EndpointResolver::prefix(), '/');
        $file = $request->is($livewire.'/upload-file', $livewire.'/preview-file/*');
        if (! $file && ! $request->is('admin', 'admin/*', $livewire.'/update')) {
            return $next($request);
        }

        $user = $request->user('web');
        abort_if($file && ! ($user instanceof User && $user->panel_enabled), 403);
        if ($user instanceof User) {
            abort_unless($this->access->allows($user, $request), 403, '当前 IP 无权访问该后台账号。');
        }
        if ($file) {
            return app(RequireAdminTotp::class)->handle($request, $next);
        }

        return $next($request);
    }
}
