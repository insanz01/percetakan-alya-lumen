<?php

use Carbon\Carbon;

/** @var \Laravel\Lumen\Routing\Router $router */

/*
|--------------------------------------------------------------------------
| Application Routes
|--------------------------------------------------------------------------
*/

$router->get('/', function () use ($router) {
    return response()->json([
        'name' => 'PrintMaster API',
        'version' => '1.0.0',
        'status' => 'running',
        'lumen' => $router->app->version(),
    ]);
});

// Health check
$router->get('/health', function () {
    // 503 bila konfigurasi keamanan (JWT_SECRET) belum benar - berguna sebagai uji setelah deploy
    try {
        \App\Support\JwtSecret::get();
    } catch (\RuntimeException $e) {
        return response()->json([
            'status' => 'error',
            'message' => 'Konfigurasi keamanan belum lengkap (JWT_SECRET).',
            'timestamp' => Carbon::now()->toIso8601String(),
        ], 503);
    }

    // Pembatas percobaan login menyimpan hitungan di cache: driver 'array' melupakannya di tiap request
    // (rate limit diam-diam tidak berfungsi). Wajib driver persisten (file/database/redis).
    if (env('CACHE_DRIVER', 'file') === 'array' && env('APP_ENV') !== 'testing') {
        return response()->json([
            'status' => 'error',
            'message' => 'CACHE_DRIVER=array tidak boleh dipakai: pembatas percobaan login tidak berfungsi.',
            'timestamp' => Carbon::now()->toIso8601String(),
        ], 503);
    }

    return response()->json([
        'status' => 'ok',
        'timestamp' => Carbon::now()->toIso8601String(),
    ]);
});

// Legacy fallback: uploads now land directly in public/uploads (see the
// 'public' disk in config/filesystems.php) and are served as plain static
// files - no PHP involved, works under any web server (incl. `php -S`
// with no router script) with nothing extra to configure. This route only
// serves files uploaded before that change, still sitting in
// storage/app/public, plus any already-issued /storage/{path} URLs from
// the older public/storage-symlink scheme. Note: under `php -S` with no
// router script, requests for a recognized static extension (.png, .jpg,
// ...) never reach this route at all if the file isn't under public/ -
// that's fine for this fallback, since it only matters on a real web
// server (Apache/nginx) or `php -S ... server.php`.
$serveUpload = function ($path) {
    // realpath() is used here to block directory traversal, but on Windows
    // it also silently returns false for paths near MAX_PATH (260 chars) -
    // easy to hit with storage/app/public/categories/2026/09/<uuid>.ext
    // nested inside a deep project folder - even when the file exists.
    // Block traversal by segment instead, so a genuinely-present file is
    // never mistaken for a missing one just because the path is long.
    if (in_array('..', explode('/', $path), true)) {
        abort(404);
    }

    $base = storage_path('app/public');
    $filePath = $base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);

    if (!is_file($filePath)) {
        abort(404);
    }

    // response()->file() returns a raw Symfony BinaryFileResponse, which has
    // no header() method - CorsMiddleware calls $response->header(...) on
    // every response and would fatal on it. response()->make() returns a
    // Laravel response that supports it.
    return response()->make(file_get_contents($filePath), 200, [
        'Content-Type' => mime_content_type($filePath) ?: 'application/octet-stream',
    ]);
};

$router->get('/uploads/{path:.*}', $serveUpload);
$router->get('/storage/{path:.*}', $serveUpload);

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

$router->group(['prefix' => 'api/v1'], function () use ($router) {

    // ==========================================
    // PUBLIC ROUTES (No Auth Required)
    // ==========================================

    // Auth
    $router->post('/auth/register', 'AuthController@register');
    $router->post('/auth/login', 'AuthController@login');
    $router->post('/auth/admin/login', 'AuthController@adminLogin');
    $router->post('/auth/admin/login/two-factor', 'AuthController@adminLoginTwoFactor');
    $router->post('/auth/reset-password', 'AuthController@resetPassword');

    // Categories (Public)
    $router->get('/categories', 'CategoryController@index');
    $router->get('/categories/{id}', 'CategoryController@show');
    $router->get('/categories/slug/{slug}', 'CategoryController@showBySlug');

    // Products (Public)
    $router->get('/products', 'ProductController@index');
    $router->get('/products/search', 'ProductController@search');
    $router->get('/products/{id}', 'ProductController@show');
    $router->get('/products/slug/{slug}', 'ProductController@showBySlug');
    $router->get('/products/category/{categorySlug}', 'ProductController@byCategory');

    // Promos (Public - validate only)
    $router->get('/promos/active', 'PromoController@active');
    $router->post('/promos/validate', 'PromoController@validateCode');

    // Settings (Public)
    $router->get('/settings/public', 'SettingController@publicSettings');

    // Contact Form (Public)
    $router->post('/contact', 'ContactController@submit');

    // Newsletter (Public)
    $router->post('/newsletter/subscribe', 'NewsletterController@subscribe');
    $router->get('/newsletter/unsubscribe/{token}', 'NewsletterController@unsubscribe');

    // Shipping (Public)
    $router->get('/shipping/methods', 'ShippingController@getMethods');
    $router->post('/shipping/calculate', 'ShippingController@calculate');
    $router->get('/shipping/provinces', 'ShippingController@getProvinces');

    // ==========================================
    // AUTHENTICATED ROUTES
    // ==========================================

    $router->group(['middleware' => 'auth'], function () use ($router) {

        // Auth
        $router->get('/auth/me', 'AuthController@me');
        $router->put('/auth/profile', 'AuthController@updateProfile');
        $router->put('/auth/password', 'AuthController@changePassword');
        $router->post('/auth/logout', 'AuthController@logout');

        // Verifikasi dua langkah (authenticator app) untuk akun admin
        $router->post('/auth/two-factor/setup', 'TwoFactorController@setup');
        $router->post('/auth/two-factor/enable', 'TwoFactorController@enable');
        $router->post('/auth/two-factor/disable', 'TwoFactorController@disable');
        $router->post('/auth/two-factor/recovery-codes', 'TwoFactorController@recoveryCodes');

        // User Orders
        $router->get('/my-orders', 'OrderController@userOrders');
        $router->post('/orders', 'OrderController@store');
        $router->get('/orders/{id}', 'OrderController@show');
        $router->get('/orders/number/{orderNumber}', 'OrderController@showByOrderNumber');

        // Shipping Addresses
        $router->get('/addresses', 'ShippingAddressController@index');
        $router->post('/addresses', 'ShippingAddressController@store');
        $router->put('/addresses/{id}', 'ShippingAddressController@update');
        $router->delete('/addresses/{id}', 'ShippingAddressController@destroy');

        // File Upload
        $router->post('/files/upload', 'FileUploadController@upload');
        $router->get('/files/{id}', 'FileUploadController@show');
        $router->get('/files/{id}/download', 'FileUploadController@download');
        $router->delete('/files/{id}', 'FileUploadController@destroy');

    });

    // ==========================================
    // ADMIN ROUTES
    // ==========================================

    $router->group(['prefix' => 'admin', 'middleware' => ['auth', 'admin']], function () use ($router) {

        // Dashboard
        $router->get('/dashboard/stats', 'OrderController@statistics');
        $router->get('/dashboard/charts', 'OrderController@charts');
        $router->get('/dashboard/customers', 'UserController@statistics');
        $router->get('/dashboard/recent-orders', 'OrderController@recentOrders');
        $router->get('/dashboard/popular-products', 'ProductController@popularProducts');

        // Categories Management
        $router->post('/categories', 'CategoryController@store');
        $router->put('/categories/{id}', 'CategoryController@update');
        $router->delete('/categories/{id}', 'CategoryController@destroy');

        // Products Management
        $router->get('/products/{id}', 'ProductController@showAdmin');
        $router->post('/products', 'ProductController@store');
        $router->put('/products/{id}', 'ProductController@update');
        $router->delete('/products/{id}', 'ProductController@destroy');

        // Product Design Templates Management
        $router->post('/products/{productId}/design-templates', 'ProductDesignTemplateController@store');
        $router->delete('/products/{productId}/design-templates/{templateId}', 'ProductDesignTemplateController@destroy');

        // Orders Management
        $router->get('/orders', 'OrderController@index');
        $router->put('/orders/{id}/status', 'OrderController@updateStatus');
        $router->put('/orders/{id}/payment-status', 'OrderController@updatePaymentStatus');

        // Customers Management
        $router->get('/customers', 'UserController@index');
        // Membuat akun (termasuk admin/staff): khusus super admin
        $router->post('/customers', ['middleware' => 'superadmin', 'uses' => 'UserController@store']);
        // Reset 2FA akun lain (perangkat hilang): khusus super admin
        $router->post('/customers/{id}/two-factor/reset', ['middleware' => 'superadmin', 'uses' => 'TwoFactorController@reset']);
        $router->get('/customers/{id}', 'UserController@show');
        $router->put('/customers/{id}', 'UserController@update');
        $router->delete('/customers/{id}', 'UserController@destroy');

        // Promos Management
        $router->get('/promos', 'PromoController@index');
        $router->get('/promos/{id}', 'PromoController@show');
        $router->post('/promos', 'PromoController@store');
        $router->put('/promos/{id}', 'PromoController@update');
        $router->delete('/promos/{id}', 'PromoController@destroy');
        $router->post('/promos/{id}/increment-usage', 'PromoController@incrementUsage');

        // Settings Management
        // Stok produk retail & stock opname
        $router->get('/stock', 'StockController@index');
        $router->get('/stock/summary', 'StockController@summary');
        $router->get('/stock/movements', 'StockController@movements');
        $router->post('/stock/{produkId}/adjust', 'StockController@adjust');
        $router->put('/stock/{produkId}/settings', 'StockController@settings');
        $router->get('/stock-opnames', 'StockOpnameController@index');
        $router->post('/stock-opnames', 'StockOpnameController@store');
        $router->get('/stock-opnames/{id}', 'StockOpnameController@show');
        $router->get('/stock-opnames/{id}/items', 'StockOpnameController@items');
        $router->put('/stock-opnames/{id}/items', 'StockOpnameController@saveItems');
        $router->post('/stock-opnames/{id}/submit', 'StockOpnameController@submit');
        $router->post('/stock-opnames/{id}/cancel', 'StockOpnameController@cancel');
        // Mengesahkan/menolak mengubah stok: khusus super admin
        $router->post('/stock-opnames/{id}/approve', ['middleware' => 'superadmin', 'uses' => 'StockOpnameController@approve']);
        $router->post('/stock-opnames/{id}/reject', ['middleware' => 'superadmin', 'uses' => 'StockOpnameController@reject']);

        // Pengaturan website: khusus super admin
        $router->group(['middleware' => 'superadmin'], function () use ($router) {
            $router->get('/settings', 'SettingController@index');
            $router->get('/settings/group/{group}', 'SettingController@byGroup');
            $router->get('/settings/{key}', 'SettingController@show');
            $router->put('/settings', 'SettingController@update');
            $router->put('/settings/{key}', 'SettingController@updateSingle');
        });

        // Contact Messages Management
        $router->get('/contact-messages', 'ContactController@index');
        $router->get('/contact-messages/stats', 'ContactController@statistics');
        $router->get('/contact-messages/{id}', 'ContactController@show');
        $router->put('/contact-messages/{id}/status', 'ContactController@updateStatus');
        $router->delete('/contact-messages/{id}', 'ContactController@destroy');

        // Newsletter Management
        $router->get('/newsletter', 'NewsletterController@index');
        $router->get('/newsletter/stats', 'NewsletterController@statistics');
        $router->get('/newsletter/export', 'NewsletterController@export');
        $router->delete('/newsletter/{id}', 'NewsletterController@destroy');

        // Files Management
        $router->get('/files', 'FileUploadController@forRelated');

        // Image Upload Management
        $router->post('/images/upload', 'ImageUploadController@uploadImage');
        $router->post('/products/{productId}/images', 'ImageUploadController@uploadProductImage');
        $router->delete('/products/{productId}/images', 'ImageUploadController@deleteProductImage');
        $router->post('/categories/{categoryId}/image', 'ImageUploadController@uploadCategoryImage');
        $router->delete('/categories/{categoryId}/image', 'ImageUploadController@deleteCategoryImage');

    });

});
