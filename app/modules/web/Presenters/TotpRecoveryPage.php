<?php
/* @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */

declare(strict_types=1);

namespace SP\Modules\Web\Presenters;

use Klein\Response;
use SP\Domain\Common\Dtos\ActionResponse;
use SP\Domain\Common\Enums\ResponseStatus;
use SP\Domain\Http\Ports\RequestService;
use SP\Modules\Web\Mvc\View\TemplateInterface;
use SP\Modules\Web\Presenters\Helpers\LayoutHelper;

use function SP\__;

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
    ): ActionResponse {
        $response->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
        if (!str_contains($this->request->getHeader('Accept'), 'text/html')) {
            return $result;
        }

        $data = is_array($result->extra) ? $result->extra : [];
        $heading = self::escape(__('Authenticator recovery'));
        $content = '';
        if ($result->status === ResponseStatus::ERROR) {
            $message = is_string($result->subject) ? $result->subject : 'Recovery verification failed';
            $content = '<p role="alert">' . self::escape(__($message)) . '</p>'
                . self::link($route === 'login/recovery' ? 'index.php?r=login/recovery' : 'index.php?r=login/logout',
                    $route === 'login/recovery' ? __('Back to recovery options') : __('Return to sign-in'));
        } elseif (isset($data['codes'])) {
            $content = '<p>' . self::escape(__('Save these recovery codes now. Each code can be used once.')) . '</p><ul>';
            foreach ($data['codes'] as $code) {
                $content .= '<li><code>' . self::escape($code) . '</code></li>';
            }
            $content .= '</ul>' . self::link('index.php', __('Continue to sysPass'));
        } elseif (isset($data['recovery'])) {
            $message = in_array('replace', $data['actions'], true)
                ? __('You signed in with a recovery code. Replace your authenticator or regenerate your recovery codes within five minutes.')
                : __('You can regenerate your recovery codes within five minutes.');
            $content = '<p>' . self::escape($message) . '</p>'
                . self::link('index.php?r=login/recovery', __('Manage authenticator recovery'))
                . self::link('index.php', __('Continue to sysPass'));
        } elseif (isset($data['resetPending'])) {
            $content = '<p>' . self::escape(__('Authenticator and recovery codes revoked. The User must enroll again at sign-in.'))
                . '</p>' . self::link('index.php?r=login/recovery', __('Back to recovery options'));
        } elseif (isset($data['url'])) {
            $content = self::link('index.php', __('Continue to sysPass'));
        } elseif (isset($data['seed'])) {
            $content = '<p>' . self::escape(__('Add this key to your authenticator, then enter the six-digit code.')) . '</p><p><code>'
                . self::escape($data['seed']) . '</code></p>'
                . self::form($route, $csrf, 'confirm', __('Confirm authenticator'),
                    ($route === 'login/enrollment' ? self::credentials() : '') . self::factor('totpCode'));
        } elseif (isset($data['actions'])) {
            $content = match ($route) {
                'login/challenge' => self::challengeForm($route, $csrf, !empty($data['factorOnly'])),
                'login/enrollment' => self::form($route, $csrf, 'start', __('Set up a new authenticator'), self::credentials()),
                'login/recovery' => self::managementForms($route, $csrf, $data['actions']),
            };
        } else {
            $content = '<p>' . self::escape(__('Authenticator recovery is unavailable.')) . '</p>'
                . self::link('index.php?r=login/logout', __('Return to sign-in'));
        }

        $this->view->setLayout('main');
        $this->view->addContentTemplate('recovery', 'login');
        $this->layout->setPage('login');
        $this->layout->initBody();
        header_remove('Cache-Control');
        header_remove('Pragma');
        $this->view->assign('recoveryHeading', $heading);
        $this->view->assign('recoveryContent', $content);
        $containsSecrets = isset($data['codes']) || isset($data['seed']);
        $this->view->assign('suppressScripts', $containsSecrets);
        if ($containsSecrets) {
            $response->header('Content-Security-Policy', "script-src 'none'");
        }
        $response->header('Content-Type', 'text/html; charset=utf-8')
            ->header('Cache-Control', 'no-store')
            ->body($this->view->render())->lock();

        return $result;
    }

    /** @param list<string> $actions */
    private static function managementForms(string $route, ?string $csrf, array $actions): string
    {
        $forms = '';
        if (in_array('regenerate', $actions, true)) {
            $forms .= self::form($route, $csrf, 'regenerate', __('Regenerate recovery codes'));
        }
        if (in_array('start', $actions, true)) {
            $forms .= self::form($route, $csrf, 'start', __('Replace authenticator'));
        }
        if (in_array('reset-user', $actions, true)) {
            $forms .= self::form($route, $csrf, 'reset-user', __('Reset verified User’s authenticator'),
                '<p><label>' . self::escape(__('User ID'))
                . ' <input type="number" name="targetId" min="1" max="65535" required></label></p>'
                . '<p><label>' . self::escape(__('Verified login'))
                . ' <input name="verifiedLogin" maxlength="50" required></label></p>'
                . '<p><label><input type="checkbox" name="confirmReset" value="yes" required> '
                . self::escape(__('I independently verified this User and confirm the reset of their authenticator and recovery codes.'))
                . '</label></p>');
        }

        return $forms . self::link('index.php', __('Continue to sysPass'));
    }

    private static function challengeForm(string $route, ?string $csrf, bool $factorOnly): string
    {
        if ($csrf === null) {
            return '';
        }

        return '<form method="post" action="index.php?r=' . self::escape($route) . '">'
            . '<input type="hidden" name="csrf" value="' . self::escape($csrf) . '">'
            . ($factorOnly ? '' : self::credentials())
            . '<p><label>' . self::escape(__('Verification method'))
            . ' <select name="action"><option value="authenticator">' . self::escape(__('Authenticator code'))
            . '</option><option value="recover">' . self::escape(__('Recovery code')) . '</option></select></label></p>'
            . '<p><label>' . self::escape(__('Verification code'))
            . ' <input name="verificationCode" autocomplete="one-time-code" required></label></p>'
            . '<p><button type="submit">' . self::escape(__('Sign in')) . '</button></p></form>';
    }

    private static function form(
        string $route,
        ?string $csrf,
        string $action,
        string $label,
        string $fields = '',
    ): string {
        if ($csrf === null) {
            return '';
        }

        return '<form method="post" action="index.php?r=' . self::escape($route) . '">'
            . '<input type="hidden" name="csrf" value="' . self::escape($csrf) . '">'
            . '<input type="hidden" name="action" value="' . self::escape($action) . '">'
            . $fields . '<p><button type="submit">' . self::escape($label) . '</button></p></form>';
    }

    private static function credentials(): string
    {
        return '<p><label>' . self::escape(__('User')) . ' <input name="user" autocomplete="username"></label></p>'
            . '<p><label>' . self::escape(__('Password'))
            . ' <input name="pass" type="password" autocomplete="current-password"></label></p>'
            . '<details><summary>' . self::escape(__('Additional unlock credentials')) . '</summary>'
            . '<p><label>' . self::escape(__('Previous Password'))
            . ' <input name="oldpass" type="password" autocomplete="off"></label></p>'
            . '<p><label>' . self::escape(__('Master Password type'))
            . ' <select name="masterpass_type"><option value="master">' . self::escape(__('Master Password'))
            . '</option><option value="temporary">' . self::escape(__('Temporary Master Password'))
            . '</option></select></label></p>'
            . '<p><label>' . self::escape(__('Master Password'))
            . ' <input name="mpass" type="password" autocomplete="off"></label></p></details>';
    }

    private static function factor(string $name): string
    {
        $label = $name === 'totpCode' ? __('Authenticator code') : __('Recovery code');
        $numeric = $name === 'totpCode' ? ' inputmode="numeric"' : '';

        return '<p><label>' . self::escape($label) . ' <input name="' . self::escape($name)
            . '" autocomplete="one-time-code"' . $numeric . ' required></label></p>';
    }

    private static function link(string $url, string $label): string
    {
        return '<p><a href="' . self::escape($url) . '">' . self::escape($label) . '</a></p>';
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
