<?php

declare(strict_types=1);

namespace Foliore\Api;

use Foliore\App;
use Foliore\Http\HttpError;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Install\InstallError;
use Foliore\Install\Installer;
use Foliore\Install\Requirements;
use Foliore\Security\Sessions;

/**
 * The installer's three calls. They only answer while config.php does not
 * exist, so once installed nobody can reach them again.
 */
final class InstallController
{
    public function __construct(private readonly App $app)
    {
    }

    public function requirements(Request $request): Response
    {
        Guard::notInstalled($this->app);
        $items = Requirements::check($this->app->root);
        return Response::json([
            'items' => $items,
            'ok' => Requirements::allRequiredMet($items),
            'https' => $request->isHttps(),
            'localNetwork' => $request->isLocalNetwork(),
            'languages' => Installer::LANGUAGES,
            'themes' => Installer::THEMES,
        ]);
    }

    public function prepare(Request $request): Response
    {
        Guard::notInstalled($this->app);
        $this->assertRequirements();
        $dataDir = Guard::string($request->json(), 'dataDir', 4096);
        try {
            $prepared = (new Installer($this->app->root))->prepare($dataDir);
        } catch (InstallError $error) {
            throw new HttpError(400, $error->getMessage());
        }
        return Response::json($prepared + ['insideWebFolder' => $prepared['probeUrl'] !== null]);
    }

    public function finish(Request $request): Response
    {
        Guard::notInstalled($this->app);
        $this->assertRequirements();
        $data = $request->json();
        $input = [
            'password' => Guard::string($data, 'password', 4096),
            'dataDir' => Guard::string($data, 'dataDir', 4096),
            'language' => Guard::string($data, 'language', 16),
            'theme' => Guard::string($data, 'theme', 16),
        ];
        if (Guard::string($data, 'passwordConfirm', 4096) !== $input['password']) {
            throw new HttpError(400, 'passwords_do_not_match');
        }
        try {
            (new Installer($this->app->root))->finish($input);
        } catch (InstallError $error) {
            throw new HttpError(400, $error->getMessage());
        }
        $this->app->reloadConfig();

        // The person who just chose the password is signed in right away.
        $now = $this->app->now();
        $session = (new Sessions($this->app->pdo()))->create($request->ip(), $request->userAgent(), $now);
        $response = Response::json(['installed' => true, 'csrf' => $session['csrf']]);
        Guard::setSessionCookie($response, $request, $session['token'], $now);
        return $response;
    }

    private function assertRequirements(): void
    {
        if (!Requirements::allRequiredMet(Requirements::check($this->app->root))) {
            throw new HttpError(409, 'requirements_not_met');
        }
    }
}
