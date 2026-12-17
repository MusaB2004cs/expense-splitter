<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // لا توجد صفحة login في الـ API: الطلب غير المصادق عليه تحت /api يأخذ 401 بدل التحويل إلى route('login')
        // (كان يسبب 500 "Route [login] not defined" للطلبات بدون Accept: application/json)
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : route('login'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // كل أخطاء /api ترجع JSON (401 و404 و422 و429...) حتى لو أرسل العميل الطلب بدون Accept: application/json
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
    })->create();
