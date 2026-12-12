<?php
/*
 * sysPass
 *
 * @author nuxsmin
 * @link https://syspass.org
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 *
 * This file is part of sysPass.
 *
 * sysPass is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * sysPass is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with sysPass.  If not, see <http://www.gnu.org/licenses/>.
 */

namespace SP\Modules\Web;

use Closure;
use Exception;
use Klein\Request;
use Klein\Response;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use ReflectionAttribute;
use ReflectionException;
use ReflectionMethod;
use SP\Core\Bootstrap\BootstrapBase;
use SP\Domain\Auth\Services\AuthException;
use SP\Domain\Core\Acl\AccountPermissionException;
use SP\Domain\Core\Acl\UnauthorizedActionException;
use SP\Domain\Core\Acl\UnauthorizedPageException;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Events\Event;
use SP\Domain\Common\Attributes\Action;
use SP\Domain\Common\Dtos\ActionResponse;
use SP\Domain\Common\Enums\ResponseStatus;
use SP\Domain\Common\Enums\ResponseType;
use SP\Domain\Common\Providers\Http;
use SP\Domain\Core\Bootstrap\BootstrapInterface;
use SP\Domain\Core\Bootstrap\ModuleInterface;
use SP\Domain\Core\Exceptions\DuplicatedItemException;
use SP\Domain\Core\Exceptions\InitializationException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SessionTimeout;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Core\Exceptions\ValidationException;
use SP\Domain\Http\Code;
use SP\Domain\Http\Header;
use SP\Domain\Http\Ports\RequestService;
use SP\Modules\Web\Controllers\Error\IndexController as ErrorIndexController;
use SP\Modules\Web\Mvc\View\TemplateInterface;
use SP\Modules\Web\Presenters\Helpers\LayoutHelper;
use SP\Modules\Web\Presenters\StandaloneErrorPage;
use SP\Modules\Web\Util\ErrorUtil;
use SP\Util\Util;
use Throwable;

use function SP\logger;
use function SP\processException;
use function SP\__;
use function SP\__u;

/**
 * Class Bootstrap
 */
final class Bootstrap extends BootstrapBase
{
    protected ModuleInterface $module;

    public static function run(BootstrapInterface $bootstrap, ModuleInterface $initModule): void
    {
        logger('------------');
        logger('Boostrap:web');

        try {
            $bootstrap->module = $initModule;
            try {
                $bootstrap->handleRequest();
            } finally {
                $bootstrap->buildInstanceFor(\SP\Domain\Crypt\Ports\MasterPasswordRequestLock::class)->release();
            }
        } catch (NotFoundExceptionInterface|ContainerExceptionInterface $e) {
            processException($e);

            die($e->getMessage());
        }
    }

    protected function configureRouter(): void
    {
        $this->router->respond(['GET', 'POST'], '@(?!/api\.php)', $this->manageWebRequest());
    }

    private static function getClassFor(string $module, string $controllerName, string $actionName): string
    {
        return sprintf(
            'SP\Modules\%s\Controllers\%s\%sController',
            ucfirst($module),
            ucfirst($controllerName),
            ucfirst($actionName)
        );
    }

    private function manageWebRequest(): Closure
    {
        return function (Request $request, Response $response) {
            logger('WEB route');

            if ($this->configData->isHttpsEnabled() && !$this->request->isHttps()) {
                $location = Http::getHttpsRedirectUrl($this->request, $this->configData->getApplicationUrl());
                $response->header(Header::CACHE_CONTROL->value, 'no-store');

                if ($location === null) {
                    $response->code(Code::BAD_REQUEST->value);

                    return $response;
                }

                return $response->redirect($location);
            }

            $controllerClass = self::getClassFor(
                $this->module->getName(),
                $this->routeContextData->controller,
                $this->routeContextData->actionName
            );

            if (!method_exists($controllerClass, $this->routeContextData->methodName)) {
                logger($controllerClass . '::' . $this->routeContextData->methodName);

                $response->code(Code::NOT_FOUND->value);
                $response->append(self::OOPS_MESSAGE);

                return $response;
            }

            $method = $this->getMethod($controllerClass);

            try {
                $this->setCors($response);

                // The authenticating server must supply REMOTE_USER independently of client headers.
                // Basic auto-login requires a matching PHP_AUTH_USER and its verified PHP_AUTH_PW.
                $this->initializeCommon(normalizeAuthHeaders: false);
                $server = $request->server();
                $principal = (string)$server->get('REMOTE_USER', '');
                $basicUser = (string)$server->get('PHP_AUTH_USER', '');
                if ($principal === '' || ($basicUser !== '' && $principal !== $basicUser)) {
                    $server->set('REMOTE_USER', '');
                    $server->set('PHP_AUTH_USER', '');
                    $server->set('PHP_AUTH_PW', '');
                } elseif ($basicUser === '') {
                    $server->set('PHP_AUTH_PW', '');
                }

                $this->module->initialize($controllerClass);

                logger(
                    sprintf(
                        'Routing call: %s::%s::%s',
                        $controllerClass,
                        $this->routeContextData->methodName,
                        print_r($this->routeContextData->methodParams, true)
                    )
                );

                /** @var ActionResponse $actionResponse */
                $actionResponse = $method->invokeArgs(
                    $this->buildInstanceFor($controllerClass),
                    Util::mapScalarParameters(
                        $controllerClass,
                        $this->routeContextData->methodName,
                        $this->routeContextData->methodParams
                    )
                );

                $this->buildResponse($method, $actionResponse, $response);
            } catch (SessionTimeout) {
                logger('Session timeout');
            } catch (UnauthorizedPageException|UnauthorizedActionException|AccountPermissionException $e) {
                $action = $method->getAttributes(Action::class)[0]->newInstance();
                if (in_array($action->responseType, [ResponseType::PLAIN_TEXT, ResponseType::BINARY], true)) {
                    $view = $this->buildInstanceFor(TemplateInterface::class);
                    ErrorUtil::showErrorInView($view, ErrorUtil::ERR_PAGE_NO_PERMISSION, false);
                    if (!$this->buildInstanceFor(RequestService::class)->isAjax()) {
                        $view->upgrade();
                        $this->buildInstanceFor(LayoutHelper::class)->getFullLayout(
                            'main',
                            $this->buildInstanceFor(AclInterface::class)
                        );
                    }
                    $response->header('X-SysPass-Access-Denied', '1');
                    $response->body($view->render());
                } else {
                    $this->buildResponse(
                        $method,
                        ActionResponse::error($e->getMessage(), $e->getHint()),
                        $response
                    );
                }

                $response->code(Code::FORBIDDEN->value);
            } catch (ValidationException|DuplicatedItemException|AuthException $e) {
                processException($e);

                $this->buildResponse(
                    $method,
                    ActionResponse::error($e->getMessage()),
                    $response
                );

                $response->code(Code::BAD_REQUEST->value);
            } catch (Throwable $e) {
                processException($e);

                $this->eventDispatcher->notify('exception', new Event($e));

                if ($controllerClass === ErrorIndexController::class && !$response->isLocked()) {
                    $this->renderStandaloneError($response);
                } else {
                    $message = $e instanceof SPException && !($e instanceof QueryException)
                        ? $e->getMessage()
                        : __u('Internal error');
                    $this->buildResponse($method, ActionResponse::error($message), $response);
                }

                $response->code(Code::INTERNAL_SERVER_ERROR->value);
            }

            return $response->send(true);
        };
    }

    private function renderStandaloneError(Response $response): void
    {
        // The themed renderer may be the source of the failure.
        $response->body(StandaloneErrorPage::render());
        // The layout can queue its Content-Type before rendering fails.
        if (!headers_sent()) {
            header_remove(Header::CONTENT_TYPE->value);
        }
        $response->header(Header::CONTENT_TYPE->value, Header::CONTENT_TYPE_HTML->value);
    }

    /**
     * @param string $controllerClass
     * @return ReflectionMethod
     * @throws InitializationException
     * @throws ReflectionException
     */
    public function getMethod(string $controllerClass): ReflectionMethod
    {
        $method = new ReflectionMethod(
            $controllerClass,
            $this->routeContextData->methodName
        );

        if ($method->getReturnType()?->getName() !== ActionResponse::class) {
            throw InitializationException::error(
                sprintf('Incorrect method return type: expected \'%s\'', ActionResponse::class)
            );
        }

        if (count($method->getAttributes(Action::class)) === 0) {
            throw InitializationException::error('Method is not defined as an action');
        }

        return $method;
    }

    /**
     * Translates the response subject at the web boundary.
     */
    private function translateResponse(ActionResponse $actionResponse): ActionResponse
    {
        $subject = $actionResponse->subject;

        if (is_string($subject)) {
            $subject = __($subject);
        } elseif (is_array($subject)) {
            $subject = array_map(
                static fn($value) => is_string($value) ? __($value) : $value,
                $subject
            );
        }

        return new ActionResponse(
            $actionResponse->status,
            $subject,
            $actionResponse->extra,
            $actionResponse->itemId
        );
    }

    /**
     * @param ReflectionMethod $method
     * @param ActionResponse $actionResponse
     * @param Response $response
     * @return void
     * @throws SPException
     * @throws Exception
     */
    protected function buildResponse(
        ReflectionMethod $method,
        ActionResponse   $actionResponse,
        Response         $response
    ): void {
        if ($response->isLocked()) {
            return;
        }

        /** @var ReflectionAttribute<Action> $attribute */
        $attribute = array_reduce(
            $method->getAttributes(Action::class),
            static fn($_, ReflectionAttribute $item) => $item
        );

        $responseType = $attribute->newInstance()->responseType;

        switch ($responseType) {
            case ResponseType::JSON:
                $this->response->header(Header::CONTENT_TYPE->value, Header::CONTENT_TYPE_JSON->value);
                $response->body(ActionResponse::toJson($this->translateResponse($actionResponse)));
                break;
            case ResponseType::PLAIN_TEXT:
            case ResponseType::BINARY:
                $bodyResponse = $responseType === ResponseType::BINARY && $actionResponse->status === ResponseStatus::OK
                    ? $actionResponse
                    : $this->translateResponse($actionResponse);
                $response->body(ActionResponse::toPlain($bodyResponse));
                break;
            case ResponseType::CALLBACK:
                if ($actionResponse->subject instanceof Closure) {
                    $actionResponse->subject->__invoke($response);
                }
                break;
            default:
                throw new Exception('Unexpected value');
        }
    }
}
