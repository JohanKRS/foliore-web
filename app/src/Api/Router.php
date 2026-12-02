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
    private const BINARY = ['uploads/part', 'books/cover', 'profile/avatar', 'ai/reference-image'];

    public function dispatch(Request $request, string $route): Response
    {
        if ($request->method === 'POST') {
            Guard::sameOrigin($request, in_array($route, self::BINARY, true));
        } elseif ($request->method !== 'GET') {
            throw new HttpError(405, 'method_not_allowed');
        }
        // A request that may take minutes, which the page follows with jobs/result.
        if (Jobs::wanted($request, $route)) {
            return (new Jobs($this->app))->start($request, $route);
        }

        $install = new InstallController($this->app);
        $auth = new AuthController($this->app);
        $settings = new SettingsController($this->app);
        $library = new LibraryController($this->app);
        $uploads = new UploadController($this->app);
        $reading = new ReadingController($this->app);
        $metadata = new MetadataController($this->app);
        $kindle = new KindleController($this->app);
        $ai = new AiController($this->app);
        $users = new UsersController($this->app);
        $profile = new ProfileController($this->app);
        $shares = new ShareController($this->app);
        $updates = new UpdatesController($this->app);
        $covers = new CoversController($this->app);
        $conversations = new AiConversationController($this->app);

        return match ($request->method . ' ' . $route) {
            'GET state' => $auth->state($request),
            'GET install/requirements' => $install->requirements($request),
            'POST install/prepare' => $install->prepare($request),
            'POST install/finish' => $install->finish($request),
            'POST auth/login' => $auth->login($request),
            'POST auth/logout' => $auth->logout($request),
            'POST auth/logout-others' => $auth->logoutOthers($request),
            'GET settings' => $settings->show($request),
            'POST settings/preferences' => $settings->preferences($request),
            'POST settings/password' => $settings->password($request),
            'POST settings/recovery-key' => $settings->recoveryKey($request),
            'GET profile/avatar' => $profile->avatar($request),
            'POST profile/avatar' => $profile->uploadAvatar($request),
            'POST profile/avatar-clear' => $profile->clearAvatar($request),
            'GET users' => $users->list($request),
            'POST users/create' => $users->create($request),
            'POST users/reset-password' => $users->resetPassword($request),
            'POST users/role' => $users->setRole($request),
            'POST users/rename' => $users->rename($request),
            'POST users/delete' => $users->delete($request),
            'GET books' => $library->list($request),
            'GET books/get' => $library->show($request),
            'GET books/cover' => $library->cover($request),
            'GET books/file' => $library->file($request),
            'GET books/original' => $library->original($request),
            'POST books/update' => $library->update($request),
            'POST books/update-batch' => $library->updateBatch($request),
            'POST books/delete' => $library->delete($request),
            'POST books/trash' => $library->moveToTrash($request),
            'POST books/restore' => $library->restore($request),
            'GET trash' => $library->trash($request),
            'POST trash/empty' => $library->emptyTrash($request),
            'POST books/cover' => $library->uploadCover($request),
            'POST books/recover-cover' => $library->recoverCover($request),
            'GET covers' => $covers->list($request),
            'GET covers/image' => $covers->image($request),
            'POST covers/use' => $covers->use($request),
            'POST covers/delete' => $covers->delete($request),
            'POST covers/original' => $covers->original($request),
            'POST books/prepare' => $library->prepare($request),
            'POST books/export' => $library->export($request),
            'POST books/open' => $library->open($request),
            'GET books/read' => $library->read($request),
            'POST books/delete-original' => $library->deleteOriginal($request),
            'POST books/cover-from-url' => $library->coverFromUrl($request),
            'GET updates' => $updates->status($request),
            'POST updates/check' => $updates->check($request),
            'POST updates/daily' => $updates->daily($request),
            'POST updates/auto-check' => $updates->autoCheck($request),
            'POST updates/start' => $updates->start($request),
            'POST updates/step' => $updates->step($request),
            'POST updates/cancel' => $updates->cancel($request),
            'POST updates/resume' => $updates->resume($request),
            'GET updates/backup' => $updates->backup($request),
            'POST updates/restore' => $updates->restore($request),
            'POST updates/backup-delete' => $updates->deleteBackup($request),
            'POST updates/dismiss' => $updates->dismiss($request),
            'POST updates/inspect' => $updates->inspect($request),
            'POST updates/repair' => $updates->repair($request),
            'POST updates/quarantine-restore' => $updates->quarantineRestore($request),
            'POST updates/quarantine-delete' => $updates->quarantineDelete($request),
            'POST updates/quarantine-delete-all' => $updates->quarantineDeleteAll($request),
            'GET shares' => $shares->list($request),
            'POST shares/create' => $shares->create($request),
            'POST shares/delete' => $shares->delete($request),
            'POST metadata/search' => $metadata->search($request),
            'POST metadata/resolve' => $metadata->resolve($request),
            'GET metadata/cover' => $metadata->cover($request),
            'GET uploads' => $uploads->pending($request),
            'POST uploads/start' => $uploads->start($request),
            'POST uploads/part' => $uploads->part($request),
            'POST uploads/finish' => $uploads->finish($request),
            'POST uploads/resolve' => $uploads->resolve($request),
            'POST uploads/cancel' => $uploads->cancel($request),
            'GET reading' => $reading->show($request),
            'POST reading/position' => $reading->position($request),
            'POST reading/finished' => $reading->finished($request),
            'POST reading/bookmark' => $reading->addBookmark($request),
            'POST reading/bookmark-delete' => $reading->deleteBookmark($request),
            'GET kindle' => $kindle->status($request),
            'POST kindle/email' => $kindle->saveEmail($request),
            'POST kindle/email-clear' => $kindle->clearEmail($request),
            'POST kindle/smtp' => $kindle->saveSmtp($request),
            'POST kindle/smtp-clear' => $kindle->clearSmtp($request),
            'POST kindle/prepare' => $kindle->prepare($request),
            'POST kindle/send' => $kindle->send($request),
            'GET ai' => $ai->status($request),
            'POST ai/key' => $ai->saveKey($request),
            'POST ai/key-clear' => $ai->clearKey($request),
            'POST ai/text-language' => $ai->saveTextLanguage($request),
            'GET ai/models' => $ai->models($request),
            'POST ai/voice-sample' => $ai->voiceSample($request),
            'POST ai/models' => $ai->saveModels($request),
            'POST ai/metadata' => $ai->metadata($request),
            'POST ai/metadata-batch' => $ai->metadataBatch($request),
            'POST ai/find-covers' => $ai->findCovers($request),
            'POST ai/fetch-cover' => $ai->fetchCover($request),
            'POST ai/cover-brief' => $ai->coverBrief($request),
            'POST ai/cover-plan' => $ai->coverPlan($request),
            'POST ai/cover-themes' => $ai->coverThemes($request),
            'POST ai/generate-cover' => $ai->generateCover($request),
            'POST ai/cover-chat' => $ai->coverChat($request),
            'POST ai/reference-image' => $ai->referenceImage($request),
            'POST ai/metadata-chat' => $ai->metadataChat($request),
            'POST ai/metadata-batch-chat' => $ai->metadataBatchChat($request),
            'POST ai/series-cover-chat' => $ai->seriesCoverChat($request),
            'POST ai/book-chat' => $ai->bookChat($request),
            'POST ai/voice-call' => $ai->voiceCall($request),
            'POST ai/enhance-sizes' => $ai->enhanceSizes($request),
            'POST ai/enhance-cover' => $ai->enhanceCover($request),
            'POST ai/reference' => $ai->reference($request),
            'POST ai/series-covers' => $ai->seriesCovers($request),
            'POST ai/series-books' => $ai->seriesBooks($request),
            'GET ai/candidate' => $ai->candidate($request),
            'POST ai/use-cover' => $ai->useCover($request),
            'GET ai/conversations' => $conversations->list($request),
            'POST ai/conversations/get' => $conversations->get($request),
            'POST ai/conversations/find' => $conversations->find($request),
            'POST ai/conversations/act' => $conversations->act($request),
            'POST ai/conversations/delete' => $conversations->delete($request),
            'POST ai/conversations/seen' => $conversations->seen($request),
            'POST ai/conversation-run' => $conversations->run($request),
            'POST jobs/result' => (new Jobs($this->app))->result($request),
            default => throw new HttpError(404, 'not_found', 'Unknown API route.'),
        };
    }
}
