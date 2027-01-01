<?php

use App\Http\Controllers\Admin\RoadmapExportController;
use App\Http\Controllers\Admin\RoadmapImageController;
use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\Banking\BankLinkCallbackController;
use App\Http\Controllers\Banking\BankLinkConnectController;
use App\Http\Controllers\Banking\LoyaltyCardImageController;
use App\Http\Controllers\BookkeepingReceiptController;
use App\Http\Controllers\BookmarkImageController;
use App\Http\Controllers\BusinessReportController;
use App\Http\Controllers\CalendarFeedController;
use App\Http\Controllers\CareerCvController;
use App\Http\Controllers\DataExportController;
use App\Http\Controllers\EmergencyFolderController;
use App\Http\Controllers\ExpenseGroupController;
use App\Http\Controllers\ExternalDocumentController;
use App\Http\Controllers\FinanceReportPdfController;
use App\Http\Controllers\FinanceTaxExportController;
use App\Http\Controllers\FinancialReportDownloadController;
use App\Http\Controllers\GoogleCalendarController;
use App\Http\Controllers\GoogleDriveController;
use App\Http\Controllers\GroupTripController;
use App\Http\Controllers\GuidePdfController;
use App\Http\Controllers\HealthDocumentController;
use App\Http\Controllers\HealthPdfController;
use App\Http\Controllers\InstagramPushController;
use App\Http\Controllers\InvoicePdfController;
use App\Http\Controllers\ItemLinkController;
use App\Http\Controllers\JournalPhotoController;
use App\Http\Controllers\KioskImageController;
use App\Http\Controllers\KioskLockController;
use App\Http\Controllers\KioskPresenceController;
use App\Http\Controllers\MealPlanPdfController;
use App\Http\Controllers\NetworkDriveController;
use App\Http\Controllers\OdysseyPlanPdfController;
use App\Http\Controllers\OfflineCaptureController;
use App\Http\Controllers\OpenLinkController;
use App\Http\Controllers\PageEmbedController;
use App\Http\Controllers\PublicCollectionController;
use App\Http\Controllers\PublicDocumentController;
use App\Http\Controllers\PublicFormController;
use App\Http\Controllers\PublicRecipeController;
use App\Http\Controllers\PublicWikiController;
use App\Http\Controllers\PushActionController;
use App\Http\Controllers\PushController;
use App\Http\Controllers\RealEstateExposeController;
use App\Http\Controllers\RealEstatePhotoController;
use App\Http\Controllers\RealEstateReceiptController;
use App\Http\Controllers\RealEstateYearController;
use App\Http\Controllers\RecipeArchiveController;
use App\Http\Controllers\RecipeCookbookController;
use App\Http\Controllers\RecipeExportController;
use App\Http\Controllers\RecipeImageController;
use App\Http\Controllers\RecipeOriginalController;
use App\Http\Controllers\RecipePdfController;
use App\Http\Controllers\RentalDocumentController;
use App\Http\Controllers\SearchSourceController;
use App\Http\Controllers\SmartHomeCameraController;
use App\Http\Controllers\SupportFileController;
use App\Http\Controllers\TaxReturnPdfController;
use App\Http\Controllers\TripCoverController;
use App\Http\Controllers\TripExportController;
use App\Http\Controllers\TripPlaceImageController;
use App\Http\Controllers\VaultController;
use App\Http\Controllers\ViewLevelController;
use App\Http\Controllers\XRechnungController;
use App\Models\Collection;
use App\Support\AppVersion;
use App\Support\LinkTargets;
use App\Support\Security\Security;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Livewire\Volt\Volt;

// The address without a path leads straight into the app (overview) or to the login.
Route::get('/', fn () => redirect()->route(auth()->check() ? 'dashboard' : 'login'))->name('home');

Volt::route('dashboard', 'dashboard')
    ->middleware(['auth', 'verified'])
    ->name('dashboard');

Route::view('profile', 'profile')
    ->middleware(['auth'])
    ->name('profile');

Volt::route('trash', 'trash.index')->middleware(['auth', 'verified'])->name('trash.index');

// Protected areas: the lock page and what it needs (App\Support\Security\Vault).
Route::middleware('auth')->controller(VaultController::class)->prefix('unlock')->name('vault.')->group(function () {
    Route::get('/', 'show')->name('unlock');
    Route::get('state', 'state')->middleware('throttle:60,1,vault-state')->name('state');
    Route::get('challenge', 'challenge')->middleware('throttle:60,1,vault-challenge')->name('challenge');
    Route::post('prove', 'prove')->middleware('throttle:60,1,vault-prove')->name('prove');
    Route::post('renew', 'renew')->middleware('throttle:10,1,vault-renew')->name('renew');
    Route::get('options', 'options')->middleware('throttle:30,1,vault-options')->name('options');
    Route::post('confirm', 'confirm')->middleware('throttle:20,1,vault-confirm')->name('confirm');
    Route::post('device', 'device')->middleware('throttle:10,1,vault-device')->name('device');
    Route::post('code', 'code')->middleware('throttle:10,1,vault-code')->name('code');
    Route::post('lock', 'lock')->name('lock');
});

Route::get('profile/export', DataExportController::class)
    ->middleware(['auth', Security::SENSITIVE])
    ->name('profile.export');

Route::post('profile/export', [DataExportController::class, 'encrypted'])
    ->middleware(['auth', 'throttle:6,1'])
    ->name('profile.export.encrypted');

// Google sends the browser back here – also from the app, where the one-time state identifies the member.
Route::get('drives/google/callback', [GoogleDriveController::class, 'callback'])->middleware('throttle:10,1')->name('drives.google.callback');

Route::middleware(['auth'])->controller(GoogleCalendarController::class)->group(function () {
    Route::get('profile/google-calendar/connect', 'connect')->name('google-calendar.connect');
    Route::get('profile/google-calendar/callback', 'callback')->name('google-calendar.callback');
    Route::delete('profile/google-calendar', 'disconnect')->name('google-calendar.disconnect');
});

Route::middleware(['auth'])->group(function () {
    Volt::route('household', 'household.show')->name('household.show');
    Volt::route('household/week', 'household.week')->name('household.week');
    Volt::route('inbox', 'inbox.index')->name('inbox.index');
    Volt::route('scan', 'scan.index')->name('scan.index');
    Volt::route('mail', 'mail.index')->name('mail.index');
    Volt::route('documents', 'documents.index')->name('documents.index');
    Volt::route('notifications', 'notifications.index')->name('notifications.index');
    Volt::route('support', 'support.index')->name('support.index');
    Volt::route('modules', 'modules.index')->name('modules.index');
    Volt::route('support/{ticket}', 'support.show')->whereNumber('ticket')->name('support.show');
    Route::get('support/files/{message}/{index}', SupportFileController::class)->whereNumber(['message', 'index'])->name('support.file')->middleware('throttle:120,1');
    Volt::route('calendar', 'calendar.index')->name('calendar.index');
    Volt::route('kiosk', 'kiosk.index')->name('kiosk.index');
    Route::get('kiosk/presence', KioskPresenceController::class)->middleware('throttle:120,1,kiosk-presence')->name('kiosk.presence');
    Route::post('kiosk/lock', [KioskLockController::class, 'lock'])->middleware('throttle:30,1,kiosk-lock')->name('kiosk.lock');
    Route::post('kiosk/unlock', [KioskLockController::class, 'unlock'])->middleware('throttle:30,1,kiosk-unlock')->name('kiosk.unlock');
    Route::get('kiosk/images/{image}', KioskImageController::class)->whereNumber('image')->name('kiosk.image');
    Volt::route('finances', 'finance-overview.index')->name('finance-overview.index');
    Volt::route('finances/reports', 'finance-reports.index')->name('finance-reports.index');
    Route::get('finances/reports/runs/{run}', FinancialReportDownloadController::class)->whereNumber('run')->name('finance-reports.download');
    Volt::route('financing', 'financing.index')->name('financing.index');
    Volt::route('insurances', 'insurance.index')->name('insurance.index');
    Volt::route('net-worth', 'net-worth.index')->name('net-worth.index');
    Volt::route('contracts', 'contracts.index')->name('contracts.index');
    Volt::route('cashflow', 'cashflow.index')->name('cashflow.index');
    Volt::route('wealth-plan', 'wealth-plan.index')->name('wealth-plan.index');
    Volt::route('retirement', 'retirement.index')->name('retirement.index');
    Volt::route('tax-return', 'tax-return.index')->name('tax-return.index');
    Route::get('tax-return/{year}/{kind}', TaxReturnPdfController::class)->whereNumber('year')->whereIn('kind', ['forms', 'overview', 'business'])->middleware('throttle:20,1')->name('tax-return.pdf');
    Volt::route('wishlist', 'wishlist.index')->name('wishlist.index');
    Volt::route('cards', 'loyalty-cards.index')->name('loyalty-cards.index');
    Volt::route('focus', 'focus.index')->name('focus.index');
    Volt::route('bookmarks', 'bookmarks.index')->name('bookmarks.index');
    Route::get('bookmarks/{bookmark}/image', BookmarkImageController::class)->whereNumber('bookmark')->name('bookmarks.image');
    Route::get('cards/{card}/image/{side}', LoyaltyCardImageController::class)->whereNumber('card')->whereIn('side', ['front', 'back'])->name('loyalty-cards.image');
    Volt::route('pantry', 'pantry.index')->name('pantry.index');
    Volt::route('search', 'search.index')->name('search.index');
    Route::get('search/source/{source}', SearchSourceController::class)->whereIn('source', ['paperless', 'drives', 'google', 'mail'])->middleware('throttle:api-240')->name('search.source');
    Volt::route('guide', 'guide.index')->name('guide.index');
    Volt::route('guide/start', 'guide.start')->name('guide.start');
    Route::get('guide.pdf', GuidePdfController::class)->middleware('throttle:20,1')->name('guide.pdf');
    Volt::route('changelog', 'changelog.index')->name('changelog');
    Volt::route('menu', 'navigation.settings')->name('navigation.settings');
    Volt::route('knowledge', 'knowledge.index')->name('knowledge.index');
    Volt::route('emergency', 'emergency.index')->middleware([Security::SENSITIVE, 'sensitive.log:emergency'])->name('emergency.index');
    Volt::route('vehicles', 'vehicles.index')->name('vehicles.index');
    Volt::route('house', 'house.index')->name('house.index');
    Volt::route('smart-home', 'smart-home.index')->name('smart-home.index')->middleware('addon:smart_home');
    Volt::route('smart-home/simple', 'smart-home.simple')->name('smart-home.simple')->middleware('addon:smart_home');
    Volt::route('smart-home/wall/{dashboard}', 'smart-home.wall')->whereNumber('dashboard')->name('smart-home.wall')->middleware('addon:smart_home');
    Route::get('smart-home/camera/{entity}', SmartHomeCameraController::class)->whereNumber('entity')->name('smart-home.camera')->middleware(['addon:smart_home', 'throttle:120,1']);
    Volt::route('automations', 'automations.index')->name('automations.index');
    Volt::route('review', 'review.index')->name('review.index');
    Volt::route('provision', 'provision.index')->name('provision.index');
    Volt::route('health', 'health.index')->middleware([Security::SENSITIVE, 'sensitive.log:health'])->name('health.index');
    Route::get('health/{profile}/vaccinations.pdf', HealthPdfController::class)->whereNumber('profile')->middleware([Security::SENSITIVE, 'sensitive.log:health'])->name('health.vaccinations');
    Route::get('health/documents/{document}/{file?}', HealthDocumentController::class)->whereNumber(['document', 'file'])->middleware([Security::SENSITIVE, 'sensitive.log:health'])->name('health.documents.show');
    Volt::route('people', 'people.index')->name('people.index');
    Volt::route('places', 'places.index')->name('places.index');
    Volt::route('learnings', 'learnings.index')->name('learnings.index');
    Volt::route('groups', 'groups.index')->name('groups.index');
    Volt::route('groups/join/{token}', 'groups.join')->middleware('throttle:20,1')->name('groups.join');
    Volt::route('groups/pages/{item}', 'groups.page')->whereNumber('item')->name('groups.page');
    Volt::route('groups/lists/{list}', 'groups.shopping')->whereNumber('list')->name('groups.shopping');
    Volt::route('groups/collections/{collection}', 'groups.collection')->whereNumber('collection')->name('groups.collection');
    Volt::route('drives', 'drives.index')->name('drives.index');
    Route::get('drives/{drive}/download', [NetworkDriveController::class, 'download'])->whereNumber('drive')->middleware('throttle:60,1')->name('drives.download');
    Route::get('drives/google/connect', [GoogleDriveController::class, 'connect'])->middleware('throttle:10,1')->name('drives.google.connect');
    Volt::route('work', 'work.index')->name('work.index');
    Volt::route('journal', 'journal.index')->name('journal.index');
    Volt::route('routine', 'routine.index')->name('routine.index');
    Volt::route('focus-hub', 'focus.hub')->name('focus-hub.index');
    Volt::route('impulses', 'impulses.index')->name('impulses.index');
    Volt::route('learn-tools', 'learn-tools.index')->name('learn-tools.index');
    Volt::route('reflect', 'reflect.index')->name('reflect.index');
    Volt::route('mandala', 'mandala.index')->name('mandala.index');
    Route::get('journal/{entry}/photos/{index}', JournalPhotoController::class)->whereNumber(['entry', 'index'])->name('journal.photo');
    Volt::route('career', 'career.index')->name('career.index');
    Route::get('career/cv', CareerCvController::class)->middleware('throttle:20,1')->name('career.cv');
    Volt::route('odyssey', 'odyssey.index')->name('odyssey.index');
    Route::get('odyssey/pdf', OdysseyPlanPdfController::class)->middleware('throttle:20,1')->name('odyssey.pdf');
    Volt::route('trips', 'trips.index')->name('trips.index');
    Volt::route('trips/packing-templates', 'trips.packing-templates')->name('trips.packing-templates');
    Volt::route('kids', 'kids.index')->name('kids.index');
    Volt::route('spaces', 'spaces.index')->name('spaces.index');
    Volt::route('spaces/{space}', 'spaces.show')->whereNumber('space')->name('spaces.show');
    Volt::route('splits', 'splits.index')->name('splits.index');
    Volt::route('splits/{group}', 'splits.show')->whereNumber('group')->name('splits.show');
    Route::get('splits/{group}/export/{format}', [ExpenseGroupController::class, 'export'])->whereNumber('group')->whereIn('format', ['csv', 'pdf'])->name('splits.export');
    Volt::route('trips/{trip}', 'trips.show')->whereNumber('trip')->name('trips.show');
    Volt::route('trips/{trip}/group', 'trips.group')->whereNumber('trip')->name('trips.group');
    Route::get('trips/{trip}/itinerary', [TripExportController::class, 'itinerary'])->whereNumber('trip')->name('trips.itinerary');
    Route::get('trips/{trip}/calendar.ics', [TripExportController::class, 'calendar'])->whereNumber('trip')->name('trips.calendar');
    Route::get('trips/{trip}/cover', TripCoverController::class)->whereNumber('trip')->name('trips.cover');
    Route::get('trips/{trip}/places/{place}/image', TripPlaceImageController::class)->whereNumber(['trip', 'place'])->name('trips.place-image');
    Volt::route('vehicles/{vehicle}', 'vehicles.show')->whereNumber('vehicle')->name('vehicles.show');
    Route::get('emergency/pdf', [EmergencyFolderController::class, 'pdf'])->middleware([Security::SENSITIVE, 'sensitive.log:emergency'])->name('emergency.pdf');
    Volt::route('quotes', 'quotes.index')->name('quotes.index');
    Volt::route('quotes/{comparison}', 'quotes.show')->whereNumber('comparison')->name('quotes.show');
    Volt::route('letters', 'letters.index')->name('letters.index');
    Volt::route('pdf-design', 'pdf.editor')->name('pdf.editor');
    Volt::route('share', 'share.target')->name('share.target');
    Volt::route('ask', 'brain.ask')->name('brain.ask');
    Volt::route('ask/convert', 'brain.convert')->name('brain.convert');
    Route::get('pages/{item}/embed', PageEmbedController::class)->whereNumber('item')->name('pages.embed');
    Volt::route('pages/{item?}', 'pages.index')->whereNumber('item')->name('pages.index');
    // Quick notes area; legacy deep links (/notes?note=ID) are redirected to the page by the component.
    Volt::route('notes', 'notes.index')->name('notes.index');
    Route::post('view-level', ViewLevelController::class)->name('view-level');
    Volt::route('notes/cleanup', 'notes.cleanup')->name('notes.cleanup');
    Route::get('link/{type}/{id}', OpenLinkController::class)->whereIn('type', LinkTargets::ALL)->whereNumber('id')->name('links.open');
    Route::get('items/{item}', ItemLinkController::class)->whereNumber('item')->name('items.show');
    Route::post('push/subscriptions', [PushController::class, 'store'])->name('push.subscribe');
    Route::delete('push/subscriptions', [PushController::class, 'destroy'])->name('push.unsubscribe');
    Route::get('push/pending', [PushController::class, 'pending'])->name('push.pending');
    Route::get('app-version', fn () => response()->json(['version' => AppVersion::label()])->header('Cache-Control', 'no-store'))->middleware('throttle:60,1')->name('app-version');
    Route::get('offline/token', [OfflineCaptureController::class, 'token'])->name('offline.token');
    Route::post('offline/capture', [OfflineCaptureController::class, 'store'])->middleware('throttle:120,1')->name('offline.capture');
    Route::get('attachments/{attachment}/{name?}', AttachmentController::class)->whereNumber('attachment')->name('attachments.show');
    Volt::route('collections', 'collections.index')->name('collections.index');
    Volt::route('collections/{collection}', 'collections.show')->whereNumber('collection')->name('collections.show');
    Volt::route('collections/{collection}/compare', 'collections.compare')->whereNumber('collection')->name('collections.compare');
    // Old task URL: the list views moved to the tasks page, board/calendar stay with the collection.
    Route::get('todos', function (Request $request) {
        $household = $request->user()->currentHousehold();
        abort_if(! $household, 403);

        return $request->hasAny(['view', 'month'])
            ? redirect()->route('collections.show', ['collection' => Collection::tasksFor($household->id)] + $request->only(['view', 'entry', 'month']))
            : redirect()->route('tasks.index', $request->filled('entry') ? ['task' => $request->query('entry')] : []);
    })->name('todos.index');
    Volt::route('tasks', 'tasks.index')->name('tasks.index');
    Volt::route('tasks/day', 'tasks.day')->name('tasks.day');
    Volt::route('tasks/family', 'tasks.family')->name('tasks.family');
    Volt::route('tasks/week', 'tasks.week')->name('tasks.week');
    Volt::route('finance', 'finance.index')->name('finance.index')->middleware('addon:finance');
    Volt::route('finance/net-pay', 'finance.net-pay')->name('finance.net-pay')->middleware('addon:finance');
    Volt::route('finance/closing', 'finance.closing')->name('finance.closing')->middleware('addon:finance');
    Route::get('finance/tax/{year}.csv', FinanceTaxExportController::class)->whereNumber('year')->name('finance.tax-export')->middleware('addon:finance');
    Route::get('finance/report.pdf', FinanceReportPdfController::class)->name('finance.report')->middleware('addon:finance');
    Route::get('paperless/{instance}/documents/{document}/{variant}', [ExternalDocumentController::class, 'paperless'])->whereNumber(['instance', 'document'])->whereIn('variant', ['thumb', 'preview', 'download'])->name('paperless.document')->middleware('throttle:120,1');
    Route::get('documents/{instance}/{document}/{variant}', [ExternalDocumentController::class, 'paperlessArchive'])->whereNumber(['instance', 'document'])->whereIn('variant', ['thumb', 'preview', 'download'])->name('paperless.archive')->middleware('throttle:120,1');
    Route::get('external-links/{link}/file', [ExternalDocumentController::class, 'file'])->whereNumber('link')->name('external-links.file');
    Volt::route('real-estate', 'real-estate.index')->name('real-estate.index')->middleware('addon:real_estate');
    Volt::route('real-estate/analysis', 'real-estate.analysis')->name('real-estate.analysis')->middleware('addon:real_estate');
    Volt::route('real-estate/receipts', 'real-estate.receipts')->name('real-estate.receipts')->middleware('addon:real_estate');
    Route::controller(RealEstateYearController::class)->prefix('real-estate/{realEstate}')->whereNumber(['realEstate', 'year'])->middleware(['addon:real_estate', 'throttle:30,1'])->group(function () {
        Route::get('report/{year}', 'report')->name('real-estate.year-report');
        Route::get('ledger/{year}.csv', 'csv')->name('real-estate.ledger-csv');
        Route::get('trades.csv', 'trades')->name('real-estate.trades-csv');
        Route::get('receipts/{year}.zip', 'zip')->name('real-estate.receipts-zip');
    });
    Volt::route('real-estate/mentor', 'real-estate.mentor')->name('real-estate.mentor')->middleware('addon:real_estate');
    Volt::route('real-estate/deposits', 'real-estate.deposits')->name('real-estate.deposits')->middleware('addon:real_estate');
    Volt::route('real-estate/tax-year', 'real-estate.tax-year')->name('real-estate.tax-year')->middleware('addon:real_estate');
    Volt::route('real-estate/bank', 'real-estate.bank')->name('real-estate.bank')->middleware('addon:real_estate');
    Route::controller(RealEstateExposeController::class)->middleware(['addon:real_estate', 'throttle:30,1'])->group(function () {
        Route::get('real-estate/bank/pdf', 'bank')->name('real-estate.bank-pdf');
        Route::get('real-estate/{realEstate}/expose/{purpose}', 'expose')->whereNumber('realEstate')->name('real-estate.expose-pdf');
    });
    Route::controller(RealEstatePhotoController::class)->prefix('real-estate/{realEstate}/photos')->whereNumber(['realEstate', 'photo'])->middleware('addon:real_estate')->group(function () {
        Route::get('zip', 'zip')->middleware('throttle:30,1')->name('real-estate.photos-zip');
        Route::get('{photo}', 'show')->name('real-estate.photo');
    });
    Volt::route('real-estate/{realEstate}', 'real-estate.show')->whereNumber('realEstate')->name('real-estate.show')->middleware('addon:real_estate');
    Volt::route('real-estate/tenants/{tenant}', 'real-estate.tenant')->whereNumber('tenant')->name('real-estate.tenant')->middleware('addon:real_estate');
    Route::get('real-estate/invoices/{invoice}/receipt', RealEstateReceiptController::class)->whereNumber('invoice')->name('real-estate.receipt')->middleware('addon:real_estate');
    Route::middleware('addon:real_estate')->controller(RentalDocumentController::class)->group(function () {
        Route::get('real-estate/rent-changes/{change}/pdf', 'rentChange')->whereNumber('change')->name('real-estate.rent-change-pdf');
        Route::get('real-estate/tenants/{tenant}/deposit', 'deposit')->whereNumber('tenant')->name('real-estate.deposit-pdf');
        Route::get('real-estate/tenants/{tenant}/notice', 'noticeConfirmation')->whereNumber('tenant')->name('real-estate.notice-pdf');
        Route::get('real-estate/tenants/{tenant}/housing-confirmation', 'housingConfirmation')->whereNumber('tenant')->name('real-estate.housing-confirmation');
        Route::get('real-estate/tenants/{tenant}/lease', 'lease')->whereNumber('tenant')->name('real-estate.lease');
        Route::get('real-estate/utility-statements/{statement}/tenants/{tenant}', 'utilityStatement')->whereNumber(['statement', 'tenant'])->name('real-estate.utility-statement');
        Route::get('real-estate/utility-statements/{statement}/tenants/{tenant}/labor', 'laborCertificate')->whereNumber(['statement', 'tenant'])->name('real-estate.labor-certificate');
        Route::get('real-estate/applicants/{applicant}/pdf', 'applicant')->whereNumber('applicant')->name('real-estate.applicant-pdf');
        Route::get('real-estate/tenants/{tenant}/index-rent', 'indexRent')->whereNumber('tenant')->name('real-estate.index-rent');
        Route::get('real-estate/tenants/{tenant}/dunning', 'dunning')->whereNumber('tenant')->name('real-estate.dunning');
        Route::get('real-estate/handovers/{handover}/pdf', 'handover')->whereNumber('handover')->name('real-estate.handover-pdf');
        Route::get('real-estate/handovers/{handover}/photos/{index}', 'handoverPhoto')->whereNumber(['handover', 'index'])->name('real-estate.handover-photo');
        Route::get('real-estate/{realEstate}/clock-poster', 'clockPoster')->whereNumber('realEstate')->name('real-estate.clock-poster');
        Route::get('real-estate/{realEstate}/times.csv', 'timesCsv')->whereNumber('realEstate')->name('real-estate.times-csv');
        Route::get('real-estate/{realEstate}/self-disclosure', 'blankSelfDisclosure')->whereNumber('realEstate')->name('real-estate.self-disclosure-form');
    });
    Volt::route('business', 'business.index')->name('business.index')->middleware('addon:business');
    Volt::route('business/invoices/create', 'business.invoice-form')->name('business.invoices.create')->middleware('addon:business');
    Volt::route('business/invoices/{invoice}/edit', 'business.invoice-form')->whereNumber('invoice')->name('business.invoices.edit')->middleware('addon:business');
    Route::get('business/invoices/{invoice}/pdf', InvoicePdfController::class)->whereNumber('invoice')->name('business.invoices.pdf')->middleware('addon:business');
    Route::get('business/invoices/{invoice}/xrechnung', XRechnungController::class)->whereNumber('invoice')->name('business.invoices.xrechnung')->middleware('addon:business');
    Volt::route('business/recurring', 'business.recurring')->name('business.recurring')->middleware('addon:business');
    Volt::route('business/time', 'business.time')->name('business.time')->middleware('addon:business');
    Volt::route('business/receipts', 'business.bookings')->name('business.bookings')->middleware('addon:business');
    Route::get('business/receipts/{entry}/file', BookkeepingReceiptController::class)->whereNumber('entry')->name('business.receipts.show')->middleware('addon:business');
    Volt::route('business/customers', 'business.customers')->name('business.customers')->middleware('addon:business');
    Volt::route('business/products', 'business.products')->name('business.products')->middleware('addon:business');
    Volt::route('business/report', 'business.report')->name('business.report')->middleware('addon:business');
    Route::get('business/report/download', BusinessReportController::class)->name('business.report.download')->middleware('addon:business');
    Volt::route('business/settings', 'business.settings')->name('business.settings')->middleware('addon:business');
    Volt::route('shopping-list', 'shopping-list.index')->name('shopping-list.index');
    Volt::route('shopping-list/scan', 'shopping-list.scan')->name('shopping-list.scan');
    Volt::route('shopping-list/offers', 'shopping-list.offers')->name('shopping-list.offers');
});

// Recipes addon (can be switched off per household on the Household page).
Route::middleware(['auth', 'addon:recipes'])->group(function () {
    Volt::route('recipes', 'recipes.index')->name('recipes.index');
    Volt::route('recipes/create', 'recipes.form')->name('recipes.create');
    Volt::route('recipes/import', 'recipes.import')->name('recipes.import');
    Volt::route('recipes/categories', 'recipes.categories')->name('recipes.categories');
    Volt::route('recipes/plan', 'recipes.plan')->name('recipes.plan');
    Volt::route('recipes/planner', 'recipes.planner')->name('recipes.planner');
    Route::get('recipes/plan.pdf', MealPlanPdfController::class)->name('recipes.plan.pdf');
    Volt::route('recipes/{recipe}', 'recipes.show')->whereNumber('recipe')->name('recipes.show');
    Volt::route('recipes/{recipe}/edit', 'recipes.form')->whereNumber('recipe')->name('recipes.edit');
    Volt::route('recipes/{recipe}/cook', 'recipes.cook')->whereNumber('recipe')->name('recipes.cook');
    Volt::route('recipes/cookbook', 'recipes.cookbook')->name('recipes.cookbook.plan');
    Route::get('recipes/cookbook.pdf', RecipeCookbookController::class)->name('recipes.cookbook');
    Route::get('recipes/archive.zip', RecipeArchiveController::class)->name('recipes.archive');
    Route::get('recipes/{recipe}/pdf', RecipePdfController::class)->whereNumber('recipe')->name('recipes.pdf');
    Route::get('recipes/{recipe}/export', RecipeExportController::class)->whereNumber('recipe')->name('recipes.export');
    Route::get('recipes/{recipe}/originals/{index}', [RecipeOriginalController::class, 'recipe'])->whereNumber(['recipe', 'index'])->name('recipes.original');
    Route::get('recipes/drafts/{draft}/originals/{index}', [RecipeOriginalController::class, 'draft'])->whereNumber(['draft', 'index'])->name('recipes.draft-original');
    Route::get('recipes/{recipe}/image', RecipeImageController::class)->whereNumber('recipe')->name('recipes.image');
    Route::get('recipes/{recipe}/photos/{index}', RecipeImageController::class)->whereNumber(['recipe', 'index'])->name('recipes.photo');
});

// Portfolio manager addon (personal securities accounts, prices, imports).
Route::middleware(['auth', 'addon:portfolio'])->prefix('portfolio')->name('portfolio.')->group(function () {
    Volt::route('/', 'portfolio.index')->name('index');
    Volt::route('transactions', 'portfolio.transactions')->name('transactions');
    Volt::route('analysis', 'portfolio.analysis')->name('analysis');
    Volt::route('recommendations', 'portfolio.recommendations')->name('recommendations');
    Volt::route('insights', 'portfolio.insights')->name('insights');
    Volt::route('market', 'portfolio.market')->name('market');
    Volt::route('discover', 'portfolio.discover')->name('discover');
    Volt::route('news', 'portfolio.news')->name('news');
    Volt::route('dividends', 'portfolio.dividends')->name('dividends');
    Volt::route('taxes', 'portfolio.taxes')->name('taxes');
    Volt::route('rebalancing', 'portfolio.rebalancing')->name('rebalancing');
    Volt::route('strategy', 'portfolio.strategy')->name('strategy');
    Volt::route('savings-plans', 'portfolio.savings')->name('savings');
    Volt::route('alerts', 'portfolio.alerts')->name('alerts');
    Volt::route('watchlist', 'portfolio.watchlist')->name('watchlist');
    Volt::route('banking', 'portfolio.banking')->middleware([Security::SENSITIVE, 'sensitive.log:banking'])->name('banking');
    Route::get('banking/link/connect', BankLinkConnectController::class)->middleware([Security::SENSITIVE, 'sensitive.log:banking'])->name('banking.link.connect');
    // No password.confirm here: this is the external return from the bank. A re-confirmation prompt
    // would silently swallow the callback (link stays "created") – the connect route already gated it.
    Route::get('banking/link/callback', BankLinkCallbackController::class)->middleware(['sensitive.log:banking'])->name('banking.link.callback');
    Volt::route('instagram', 'portfolio.instagram')->name('instagram');
    Volt::route('import', 'portfolio.import')->name('import');
    Volt::route('settings', 'portfolio.settings')->name('settings');
    Volt::route('securities/{symbol}', 'portfolio.security')->where('symbol', '[A-Za-z0-9.\-^=]{1,32}')->name('security');
});

// Public recipe links (no login; only recipes someone shared, see PublicRecipeController).
Route::middleware('throttle:60,1')->group(function () {
    Route::get('r/{token}', [PublicRecipeController::class, 'show'])->name('recipes.public');
    Volt::route('apply/{token}', 'rental.apply')->where('token', '[A-Za-z0-9]+')->name('rental.apply');
    Volt::route('clock/{token}', 'real-estate.clock')->where('token', '[A-Za-z0-9]+')->name('real-estate.clock');
    Volt::route('s/{token}', 'shopping-list.shared')->where('token', '[A-Za-z0-9]+')->name('shopping-list.shared');
    Route::get('k/{token}', [ExpenseGroupController::class, 'shared'])->where('token', '[A-Za-z0-9]+')->name('splits.public');
    Route::controller(GroupTripController::class)->where(['token' => '[A-Za-z0-9]+', 'file' => '[0-9]+'])->group(function () {
        Route::get('g/{token}', 'folder')->name('trips.folder');
        Route::post('g/{token}', 'unlock')->middleware('throttle:10,1')->name('trips.folder.unlock');
        Route::get('g/{token}/files/{file}', 'file')->name('trips.folder.file');
        Route::post('g/{token}/feedback', 'feedback')->middleware('throttle:10,1')->name('trips.folder.feedback');
        Route::get('gp/{token}', 'participant')->name('trips.participant');
        Route::post('gp/{token}', 'reply')->middleware('throttle:10,1')->name('trips.participant.reply');
        Route::get('gp/{token}/files/{file}', 'participantFile')->name('trips.participant.file');
        Route::post('gp/{token}/feedback', 'participantFeedback')->middleware('throttle:10,1')->name('trips.participant.feedback');
    });
    Route::get('c/{token}', PublicCollectionController::class)->where('token', '[A-Za-z0-9]+')->name('collections.public');
    Route::get('f/{token}', [PublicFormController::class, 'show'])->where('token', '[A-Za-z0-9]+')->name('collections.form');
    Route::post('f/{token}', [PublicFormController::class, 'store'])->where('token', '[A-Za-z0-9]+')->middleware('throttle:10,1')->name('collections.form.store');
    Route::get('w/{token}', PublicWikiController::class)->where('token', '[A-Za-z0-9]+')->name('pages.public');
    Route::get('r/{token}/image', [PublicRecipeController::class, 'image'])->name('recipes.public.image');
    Volt::route('emergency/access/{token}', 'emergency.access')->where('token', '[A-Za-z0-9]+')->name('emergency.access');
    Route::get('emergency/access/{token}/pdf', [EmergencyFolderController::class, 'sharedPdf'])->where('token', '[A-Za-z0-9]+')->name('emergency.shared-pdf');
    Volt::route('tenant/{token}', 'rental.portal')->where('token', '[A-Za-z0-9]+')->name('rental.portal');
    Route::controller(RentalDocumentController::class)->where(['token' => '[A-Za-z0-9]+'])->group(function () {
        Route::get('tenant/{token}/lease', 'portalLease')->name('rental.portal.lease');
        Route::get('tenant/{token}/statements/{statement}', 'portalStatement')->whereNumber('statement')->name('rental.portal.statement');
        Route::get('tenant/{token}/handovers/{handover}', 'portalHandover')->whereNumber('handover')->name('rental.portal.handover');
    });
    Route::get('calendar/{token}.ics', CalendarFeedController::class)->where('token', '[A-Za-z0-9]+')->name('calendar.feed');
    Route::get('d/{token}', [PublicDocumentController::class, 'show'])->where('token', '[A-Za-z0-9]+')->name('documents.public');
    Route::get('d/{token}/pdf', [PublicDocumentController::class, 'pdf'])->where('token', '[A-Za-z0-9]+')->name('documents.public.pdf');
    Route::post('d/{token}/accept', [PublicDocumentController::class, 'accept'])->where('token', '[A-Za-z0-9]+')->name('documents.public.accept');
});

// Buttons in push notifications: the secret link is the authorisation (works once, for a few hours).
Route::post('push-less/{user}/{topic}', [PushActionController::class, 'less'])->middleware(['signed', 'throttle:30,1'])->name('push.less');
Route::post('push-task/{user}/{task}/{action}', [PushActionController::class, 'task'])->whereNumber('task')->whereIn('action', ['accept', 'back', 'done', 'tomorrow'])->middleware(['signed', 'throttle:30,1'])->name('push.task');
Route::post('push-shopping/{user}/{list}/{action}', [PushActionController::class, 'shopping'])->whereNumber('list')->whereIn('action', ['today', 'tomorrow', 'saturday'])->middleware(['signed', 'throttle:30,1'])->name('push.shopping');
Route::get('push-actions/{token}', [PushActionController::class, 'show'])->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:30,1')->name('push-actions.show');
Route::post('push-actions/{token}', [PushActionController::class, 'answer'])->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:30,1')->name('push-actions.answer');
Volt::route('admin/overview', 'admin.overview')->middleware(['auth', 'can:admin'])->name('admin.overview');
Volt::route('admin', 'admin.system')->middleware(['auth', 'can:admin'])->name('admin.system');
Volt::route('admin/households', 'admin.households')->middleware(['auth', 'can:admin'])->name('admin.households');
Volt::route('admin/users', 'admin.users')->middleware(['auth', 'can:admin'])->name('admin.users');
Volt::route('admin/modules', 'admin.modules')->middleware(['auth', 'can:admin'])->name('admin.modules');
Volt::route('admin/support', 'admin.support')->middleware(['auth', 'can:admin'])->name('admin.support');
Volt::route('admin/support/macros', 'admin.support-macros')->middleware(['auth', 'can:admin'])->name('admin.support.macros');
Volt::route('admin/support/{ticket}', 'admin.support-ticket')->whereNumber('ticket')->middleware(['auth', 'can:admin'])->name('admin.support.ticket');
Volt::route('admin/roadmap', 'admin.roadmap')->middleware(['auth', 'can:admin'])->name('admin.roadmap');
Route::get('admin/roadmap/export.md', RoadmapExportController::class)->middleware(['auth', 'can:admin'])->name('admin.roadmap.export');
Route::get('admin/roadmap/images/{image}', RoadmapImageController::class)->whereNumber('image')->middleware(['auth', 'can:admin'])->name('admin.roadmap.image');
Volt::route('admin/log', 'admin.audit')->middleware(['auth', 'can:admin'])->name('admin.audit');
Volt::route('admin/logins', 'admin.logins')->middleware(['auth', 'can:admin'])->name('admin.logins');
Volt::route('admin/settings', 'admin.settings')->middleware(['auth', 'can:admin'])->name('admin.settings');

// Instagram videos analysed on another machine (header X-Push-Key, no session).
Route::post('api/instagram/push', InstagramPushController::class)
    ->withoutMiddleware([ValidateCsrfToken::class])->middleware('throttle:30,1')->name('instagram.push');

require __DIR__.'/auth.php';
