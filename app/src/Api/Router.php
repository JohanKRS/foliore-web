<?php

declare(strict_types=1);

namespace Foliore\Api;

use Foliore\App;
use Foliore\Background\Jobs;
use Foliore\Http\HttpError;
use Foliore\Http\Request;
use Foliore\Http\Response;

/**
 * The JSON API, reached at index.php?api=<route> so it works without URL
 * rewriting. Every POST must carry the X-Foliore-Request header and a JSON
 * body: a page on another site cannot send either without the browser asking
 * this server first, and this server never says yes. Signed-in POSTs also
 * carry the session's CSRF token.
 */
final class Router
{
    public function __construct(private readonly App $app)
    {
    }

    /** Routes that take a raw file body instead of JSON. */
    private const BINARY = ['uploads/part', 'books/cover', 'covers/add', 'profile/avatar', 'ai/reference-image'];

    /** @var array<string, array{class-string, string}> */
    private const ROUTES = [
        'GET state' => [AuthController::class, 'state'],
        'GET install/requirements' => [InstallController::class, 'requirements'],
        'POST install/prepare' => [InstallController::class, 'prepare'],
        'POST install/finish' => [InstallController::class, 'finish'],
        'POST auth/login' => [AuthController::class, 'login'],
        'POST auth/logout' => [AuthController::class, 'logout'],
        'POST auth/logout-others' => [AuthController::class, 'logoutOthers'],
        'POST auth/device' => [DevicesController::class, 'signIn'],
        'GET devices' => [DevicesController::class, 'list'],
        'POST devices/code' => [DevicesController::class, 'code'],
        'POST devices/code-cancel' => [DevicesController::class, 'cancelCode'],
        'POST devices/sign-out' => [DevicesController::class, 'signOut'],
        'POST devices/rename' => [DevicesController::class, 'rename'],
        'GET device/library' => [DeviceLibraryController::class, 'library'],
        'GET device/file' => [DeviceLibraryController::class, 'file'],
        'GET dictionaries' => [DictionariesController::class, 'show'],
        'POST dictionaries/definitions' => [DictionariesController::class, 'definitions'],
        'POST dictionaries/install' => [DictionariesController::class, 'install'],
        'POST dictionaries/remove' => [DictionariesController::class, 'remove'],
        'GET dictionary/lookup' => [DictionariesController::class, 'lookup'],
        'GET device/dictionaries' => [DictionariesController::class, 'deviceList'],
        'GET device/dictionary-file' => [DictionariesController::class, 'deviceFile'],
        'GET settings' => [SettingsController::class, 'show'],
        'POST settings/preferences' => [SettingsController::class, 'preferences'],
        'POST settings/password' => [SettingsController::class, 'password'],
        'POST settings/recovery-key' => [SettingsController::class, 'recoveryKey'],
        'GET profile/avatar' => [ProfileController::class, 'avatar'],
        'POST profile/avatar' => [ProfileController::class, 'uploadAvatar'],
        'POST profile/avatar-clear' => [ProfileController::class, 'clearAvatar'],
        'GET mcp' => [McpController::class, 'status'],
        'POST mcp/token' => [McpController::class, 'token'],
        'POST mcp/revoke' => [McpController::class, 'revoke'],
        'GET users' => [UsersController::class, 'list'],
        'POST users/create' => [UsersController::class, 'create'],
        'POST users/reset-password' => [UsersController::class, 'resetPassword'],
        'POST users/role' => [UsersController::class, 'setRole'],
        'POST users/rename' => [UsersController::class, 'rename'],
        'POST users/delete' => [UsersController::class, 'delete'],
        'GET books' => [LibraryController::class, 'list'],
        'GET books/get' => [LibraryController::class, 'show'],
        'GET books/cover' => [LibraryController::class, 'cover'],
        'GET books/file' => [LibraryController::class, 'file'],
        'GET books/original' => [LibraryController::class, 'original'],
        'POST books/update' => [LibraryController::class, 'update'],
        'POST books/update-batch' => [LibraryController::class, 'updateBatch'],
        'POST books/delete' => [LibraryController::class, 'delete'],
        'POST books/rating' => [LibraryController::class, 'rate'],
        'POST books/trash' => [LibraryController::class, 'moveToTrash'],
        'POST books/restore' => [LibraryController::class, 'restore'],
        'GET trash' => [LibraryController::class, 'trash'],
        'POST trash/empty' => [LibraryController::class, 'emptyTrash'],
        'POST books/cover' => [LibraryController::class, 'uploadCover'],
        'POST books/recover-cover' => [LibraryController::class, 'recoverCover'],
        'GET covers' => [CoversController::class, 'list'],
        'GET covers/image' => [CoversController::class, 'image'],
        'POST covers/use' => [CoversController::class, 'use'],
        'POST covers/add' => [CoversController::class, 'add'],
        'POST covers/delete' => [CoversController::class, 'delete'],
        'POST covers/original' => [CoversController::class, 'original'],
        'POST books/prepare' => [LibraryController::class, 'prepare'],
        'POST books/export' => [LibraryController::class, 'export'],
        'POST books/open' => [LibraryController::class, 'open'],
        'GET books/read' => [LibraryController::class, 'read'],
        'POST books/delete-original' => [LibraryController::class, 'deleteOriginal'],
        'POST books/clean-check' => [LibraryController::class, 'cleanCheck'],
        'POST books/clean' => [LibraryController::class, 'clean'],
        'POST books/cover-from-url' => [LibraryController::class, 'coverFromUrl'],
        'GET updates' => [UpdatesController::class, 'status'],
        'POST updates/check' => [UpdatesController::class, 'check'],
        'POST updates/daily' => [UpdatesController::class, 'daily'],
        'POST updates/auto-check' => [UpdatesController::class, 'autoCheck'],
        'POST updates/start' => [UpdatesController::class, 'start'],
        'POST updates/step' => [UpdatesController::class, 'step'],
        'POST updates/cancel' => [UpdatesController::class, 'cancel'],
        'POST updates/resume' => [UpdatesController::class, 'resume'],
        'GET updates/backup' => [UpdatesController::class, 'backup'],
        'POST updates/restore' => [UpdatesController::class, 'restore'],
        'POST updates/backup-delete' => [UpdatesController::class, 'deleteBackup'],
        'POST updates/dismiss' => [UpdatesController::class, 'dismiss'],
        'POST updates/inspect' => [UpdatesController::class, 'inspect'],
        'POST updates/repair' => [UpdatesController::class, 'repair'],
        'POST updates/quarantine-restore' => [UpdatesController::class, 'quarantineRestore'],
        'POST updates/quarantine-delete' => [UpdatesController::class, 'quarantineDelete'],
        'POST updates/quarantine-delete-all' => [UpdatesController::class, 'quarantineDeleteAll'],
        'GET shares' => [ShareController::class, 'list'],
        'POST shares/create' => [ShareController::class, 'create'],
        'POST shares/delete' => [ShareController::class, 'delete'],
        'POST metadata/search' => [MetadataController::class, 'search'],
        'POST metadata/resolve' => [MetadataController::class, 'resolve'],
        'GET metadata/cover' => [MetadataController::class, 'cover'],
        'POST metadata/covers' => [MetadataController::class, 'covers'],
        'GET uploads' => [UploadController::class, 'pending'],
        'POST uploads/start' => [UploadController::class, 'start'],
        'POST uploads/part' => [UploadController::class, 'part'],
        'POST uploads/finish' => [UploadController::class, 'finish'],
        'POST uploads/resolve' => [UploadController::class, 'resolve'],
        'POST uploads/cancel' => [UploadController::class, 'cancel'],
        'POST uploads/link' => [UploadController::class, 'link'],
        'POST uploads/link-book' => [UploadController::class, 'linkBook'],
        'GET reading' => [ReadingController::class, 'show'],
        'POST reading/position' => [ReadingController::class, 'position'],
        'POST reading/finished' => [ReadingController::class, 'finished'],
        'POST reading/status' => [ReadingController::class, 'status'],
        'POST reading/read-on' => [ReadingController::class, 'readOn'],
        'GET stats' => [ReadingController::class, 'stats'],
        'POST reading/bookmark' => [ReadingController::class, 'addBookmark'],
        'POST reading/bookmark-delete' => [ReadingController::class, 'deleteBookmark'],
        'GET kindle' => [KindleController::class, 'status'],
        'POST kindle/email' => [KindleController::class, 'saveEmail'],
        'POST kindle/email-clear' => [KindleController::class, 'clearEmail'],
        'POST kindle/smtp' => [KindleController::class, 'saveSmtp'],
        'POST kindle/smtp-clear' => [KindleController::class, 'clearSmtp'],
        'POST kindle/prepare' => [KindleController::class, 'prepare'],
        'POST kindle/send' => [KindleController::class, 'send'],
        'GET ai' => [AiController::class, 'status'],
        'POST ai/key' => [AiController::class, 'saveKey'],
        'POST ai/key-clear' => [AiController::class, 'clearKey'],
        'POST ai/text-language' => [AiController::class, 'saveTextLanguage'],
        'GET ai/models' => [AiController::class, 'models'],
        'POST ai/voice-sample' => [AiController::class, 'voiceSample'],
        'POST ai/models' => [AiController::class, 'saveModels'],
        'POST ai/metadata' => [AiController::class, 'metadata'],
        'POST ai/metadata-batch' => [AiController::class, 'metadataBatch'],
        'POST ai/find-covers' => [AiController::class, 'findCovers'],
        'POST ai/fetch-cover' => [AiController::class, 'fetchCover'],
        'POST ai/cover-brief' => [AiController::class, 'coverBrief'],
        'POST ai/cover-plan' => [AiController::class, 'coverPlan'],
        'POST ai/cover-themes' => [AiController::class, 'coverThemes'],
        'POST ai/cover-preset-from-description' => [AiController::class, 'coverPresetFromDescription'],
        'GET ai/cover-presets' => [AiController::class, 'coverPresets'],
        'POST ai/cover-presets' => [AiController::class, 'saveCoverPresets'],
        'POST ai/cover-preset-from-cover' => [AiController::class, 'coverPresetFromCover'],
        'POST ai/generate-cover' => [AiController::class, 'generateCover'],
        'POST ai/cover-chat' => [AiController::class, 'coverChat'],
        'POST ai/reference-image' => [AiController::class, 'referenceImage'],
        'POST ai/metadata-chat' => [AiController::class, 'metadataChat'],
        'POST ai/metadata-batch-chat' => [AiController::class, 'metadataBatchChat'],
        'POST ai/series-cover-chat' => [AiController::class, 'seriesCoverChat'],
        'POST ai/book-chat' => [AiController::class, 'bookChat'],
        'POST ai/voice-call' => [AiController::class, 'voiceCall'],
        'POST ai/enhance-sizes' => [AiController::class, 'enhanceSizes'],
        'POST ai/reference' => [AiController::class, 'reference'],
        'POST ai/series-covers' => [AiController::class, 'seriesCovers'],
        'POST ai/series-books' => [AiController::class, 'seriesBooks'],
        'GET ai/candidate' => [AiController::class, 'candidate'],
        'POST ai/use-cover' => [AiController::class, 'useCover'],
        'GET ai/conversations' => [AiConversationController::class, 'list'],
        'POST ai/conversations/get' => [AiConversationController::class, 'get'],
        'POST ai/conversations/find' => [AiConversationController::class, 'find'],
        'POST ai/conversations/act' => [AiConversationController::class, 'act'],
        'POST ai/conversations/delete' => [AiConversationController::class, 'delete'],
        'POST ai/conversations/seen' => [AiConversationController::class, 'seen'],
        'POST ai/conversations/prompt' => [AiConversationController::class, 'prompt'],
        'POST ai/conversation-run' => [AiConversationController::class, 'run'],
        'POST jobs/result' => [Jobs::class, 'result'],
        'POST jobs/cancel' => [Jobs::class, 'cancel'],
    ];

    /**
     * What a device (Foliore for Kindle) may do with its token: read the
     * library and its covers, keep its reading in step, rate books, talk
     * with the AI and take the dictionaries. It changes no book and no setting.
     */
    private const DEVICE_ROUTES = [
        'GET state', 'POST auth/logout', 'GET device/library', 'GET device/file', 'GET books', 'GET books/get', 'GET books/cover',
        'GET profile/avatar', 'POST books/rating', 'GET reading', 'POST reading/position', 'POST reading/status', 'POST reading/finished',
        'POST reading/read-on', 'GET stats', 'POST reading/bookmark', 'POST reading/bookmark-delete', 'GET ai', 'GET ai/conversations',
        'POST ai/conversations/get', 'POST ai/conversations/find', 'POST ai/conversations/act', 'POST ai/conversations/seen', 'POST ai/conversation-run',
        'POST ai/book-chat', 'GET device/dictionaries', 'GET device/dictionary-file', 'GET dictionary/lookup',
        'POST jobs/result',
    ];

    public function dispatch(Request $request, string $route): Response
    {
        if ($request->method === 'POST') {
            Guard::sameOrigin($request, in_array($route, self::BINARY, true));
        } elseif ($request->method !== 'GET') {
            throw new HttpError(405, 'method_not_allowed');
        }
        if (!$request->internal && Guard::deviceToken($request) !== null && !in_array($request->method . ' ' . $route, self::DEVICE_ROUTES, true)) {
            throw new HttpError(403, 'not_for_devices', 'A device cannot do this.');
        }
        // A request that may take minutes, which the page follows with jobs/result.
        if (Jobs::wanted($request, $route)) {
            return (new Jobs($this->app))->start($request, $route);
        }

        $target = self::ROUTES[$request->method . ' ' . $route] ?? null;
        if ($target === null) {
            throw new HttpError(404, 'not_found', 'Unknown API route.');
        }
        [$controller, $action] = $target;
        return (new $controller($this->app))->$action($request);
    }
}
