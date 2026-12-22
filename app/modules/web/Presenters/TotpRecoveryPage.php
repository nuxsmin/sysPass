<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Presenters;

use BaconQrCode\Renderer\GDLibRenderer;
use BaconQrCode\Writer;
use Klein\Response;
use SP\Domain\Common\Dtos\ActionResponse;
use SP\Domain\Common\Enums\ResponseStatus;
use SP\Domain\Http\Ports\RequestService;
use SP\Modules\Web\Mvc\View\TemplateInterface;
use SP\Modules\Web\Presenters\Helpers\LayoutHelper;

final readonly class TotpRecoveryPage
{
    public function __construct(
        private RequestService $request,
        private LayoutHelper $layout,
        private TemplateInterface $view,
    ) {
    }

    public function respond(
        Response $response,
        string $route,
        ?string $csrf,
        ActionResponse $result,
        ?int $userId = null,
    ): ActionResponse {
        $response->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
        $data = is_array($result->extra) ? $result->extra : [];
        if (!str_contains($this->request->getHeader('Accept'), 'text/html')) {
            foreach (['replacementCandidate', 'enrollmentCandidate'] as $field) {
                if (isset($data[$field], $data['seed'])) {
                    return ActionResponse::ok('', [
                        'qr' => self::enrollmentQr($data['seed'], $userId),
                        $field => $data[$field],
                    ]);
                }
            }
            return $result;
        }

        if (isset($data['retrySecurity'])) {
            $response->redirect('index.php?r=userSettingsManager/index&tab=security&recovery=retry', 303);

            return $result;
        }
        if (isset($data['url']) && !isset($data['codes'])) {
            $response->redirect($data['url'], 303);

            return $result;
        }

        $this->view->setLayout('main');
        $this->view->addContentTemplate('recovery', 'login');
        $this->layout->setPage('login');
        $this->layout->initBody();
        header_remove('Cache-Control');
        header_remove('Pragma');
        $this->view->assign('totpRoute', $route);
        $this->view->assign('totpCsrf', $csrf);
        $this->view->assign('totpError', $result->status === ResponseStatus::ERROR
            ? (is_string($result->subject) ? $result->subject : 'Recovery verification failed')
            : null);
        $suppressScripts = $route === 'login/challenge' || isset($data['codes']) || isset($data['seed']);
        if (isset($data['seed'])) {
            $this->view->assign('totpQr', self::enrollmentQr($data['seed'], $userId));
            unset($data['seed']);
        }
        $this->view->assign('totpData', $data);
        $this->view->assign('suppressScripts', $suppressScripts);
        if ($suppressScripts) {
            $response->header('Content-Security-Policy', "script-src 'none'");
        }
        $response->header('Content-Type', 'text/html; charset=utf-8')
            ->header('Cache-Control', 'no-store')
            ->body($this->view->render())->lock();

        return $result;
    }

    private static function enrollmentQr(#[\SensitiveParameter] string $seed, ?int $userId): string
    {
        $label = rawurlencode('User ' . $userId);
        $uri = 'otpauth://totp/sysPass:' . $label . '?' . http_build_query([
            'secret' => $seed,
            'issuer' => 'sysPass',
            'algorithm' => 'SHA1',
            'digits' => 6,
            'period' => 30,
        ], '', '&', PHP_QUERY_RFC3986);
        $png = (new Writer(new GDLibRenderer(216)))->writeString($uri);

        return base64_encode($png);
    }
}
