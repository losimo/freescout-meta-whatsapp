<?php

// FreeScout registra les seves rutes dins de Route::prefix(Helper::getSubdirectory())
// al RouteServiceProvider, però el routes.php d'un mòdul es carrega des de
// start.php, fora d'aquell grup. Sense afegir-hi el subdirectori nosaltres, una
// instal·lació sota /tickets deixa el mòdul sencer inabastable: la pantalla de
// configuració fa 404 i el webhook també, o sigui que Meta tampoc hi entrega.
// En una instal·lació a l'arrel getSubdirectory() torna una cadena buida i no
// canvia res, que és per què això va passar desapercebut. Issue #33.

// Administració (sessió + autenticació; el controlador comprova isAdmin()).
//
// ReportDatabaseErrorsWithoutValues first in both groups (3.8.0): a failed
// query in a controller is reported without the values of its statement,
// which carry phone numbers and Meta's message IDs. A guard in
// Tests/RegressionGuardsTest.php fails on a group without it.
Route::group([
    'middleware' => [\Modules\MetaWhatsApp\Http\Middleware\ReportDatabaseErrorsWithoutValues::class, 'web', 'auth'],
    'prefix'     => \Helper::getSubdirectory() . '/meta-whatsapp',
    'namespace'  => 'Modules\MetaWhatsApp\Http\Controllers',
], function () {
    Route::get('/settings', 'MetaWhatsAppController@settings')->name('metawhatsapp.settings');
    Route::get('/settings/create', 'MetaWhatsAppController@create')->name('metawhatsapp.create');
    Route::get('/settings/events', 'MetaWhatsAppController@accountEvents')->name('metawhatsapp.account_events');

    // Right of erasure (GDPR / RGPD): search and erasure of what the
    // module holds about one person. The search is POST on purpose, see
    // the controller.
    Route::get('/erasure', 'MetaWhatsAppController@erasure')->name('metawhatsapp.erasure');
    Route::post('/erasure/search', 'MetaWhatsAppController@erasureSearch')->name('metawhatsapp.erasure_search');
    Route::post('/erasure/erase', 'MetaWhatsAppController@erasureErase')->name('metawhatsapp.erasure_erase');
    Route::post('/settings', 'MetaWhatsAppController@store')->name('metawhatsapp.store');
    Route::post('/diagnostics', 'MetaWhatsAppController@updateDiagnostics')->name('metawhatsapp.diagnostics');
    Route::get('/settings/{id}/edit', 'MetaWhatsAppController@edit')->name('metawhatsapp.edit');
    Route::put('/settings/{id}', 'MetaWhatsAppController@update')->name('metawhatsapp.update');
    Route::delete('/settings/{id}', 'MetaWhatsAppController@destroy')->name('metawhatsapp.destroy');
    Route::post('/settings/{id}/test-connection', 'MetaWhatsAppController@testConnection')->name('metawhatsapp.test_connection');
    Route::post('/settings/{id}/subscribe-webhook', 'MetaWhatsAppController@subscribeWebhook')->name('metawhatsapp.subscribe_webhook');

    // Banner de finestra expirada: enviament manual de la plantilla de recuperació.
    Route::post('/conversation/{id}/send-template', 'MetaWhatsAppController@sendTemplate')->name('metawhatsapp.send_template');

    // Live refresh del rellotge/banner de finestra (issues #41/#42).
    Route::get('/conversation/{id}/window-state', 'MetaWhatsAppController@windowState')->name('metawhatsapp.window_state');

    // Picker de plantilles en viu (fetch dinàmic de Meta + variables).
    Route::get('/conversation/{id}/templates', 'MetaWhatsAppController@browseTemplates')->name('metawhatsapp.browse_templates');
    Route::post('/conversation/{id}/send-dynamic-template', 'MetaWhatsAppController@sendDynamicTemplate')->name('metawhatsapp.send_dynamic_template');
});

// Webhook de Meta: stateless, SENSE el grup 'web' (sense sessió ni CSRF — spike H5/A7).
Route::group([
    'middleware' => [\Modules\MetaWhatsApp\Http\Middleware\ReportDatabaseErrorsWithoutValues::class],
    'prefix'     => \Helper::getSubdirectory() . '/meta-whatsapp',
    'namespace'  => 'Modules\MetaWhatsApp\Http\Controllers',
], function () {
    Route::get('/webhook', 'WebhookController@verify')->name('metawhatsapp.webhook.verify');
    Route::post('/webhook', 'WebhookController@receive')->name('metawhatsapp.webhook.receive');
});
