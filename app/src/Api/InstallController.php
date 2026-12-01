<?php

declare(strict_types=1);

namespace Foliore\Api;

use Foliore\Accounts\Accounts;
use Foliore\App;
use Foliore\Config;
use Foliore\Http\HttpError;
use Foliore\Http\Request;
use Foliore\Http\Response;
use Foliore\Install\InstallError;
use Foliore\Install\Installer;
use Foliore\Install\Requirements;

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
            'dataDir' => Config::defaultDataDir($this->app->root),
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
            'username' => Guard::string($data, 'username', 1024),
            'dataDir' => Guard::string($data, 'dataDir', 4096),
            'language' => Guard::string($data, 'language', 16),
            'theme' => Guard::string($data, 'theme', 16),
            'recoveryKey' => Guard::string($data, 'recoveryKey', 256),
        ];
        if (Guard::string($data, 'passwordConfirm', 4096) !== $input['password']) {
            throw new HttpError(400, 'passwords_do_not_match');
        }
        try {
            $result = (new Installer($this->app->root))->finish($input);
        } catch (InstallError $error) {
            throw new HttpError(400, $error->getMessage());
        }
        $this->app->reloadConfig();

        // The person who just chose the password is signed in right away.
        $this->app->bindAccount($result['account']);
        (new Accounts($this->app->instancePdo()))->touchSignIn($result['account']->id, $this->app->now());
        return Guard::signedIn($this->app, $request, $result['account'], $result['key'], ['installed' => true, 'recoveryKey' => $result['recoveryKey']]);
    }

    private function assertRequirements(): void
    {
        if (!Requirements::allRequiredMet(Requirements::check($this->app->root))) {
            throw new HttpError(409, 'requirements_not_met');
        }
    }
}
