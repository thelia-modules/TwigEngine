<?php

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace TwigEngine\Service;

use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Router;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Model\ConfigQuery;
use Thelia\Model\LangQuery;
use Thelia\Model\RewritingUrlQuery;
use Thelia\Tools\URL;

readonly class URLService
{
    public function __construct(
        private RequestStack $requestStack,
        private ContainerInterface $container
    ) {
    }

    /**
     * $referenceType (a UrlGeneratorInterface constant) applies to router-generated URLs; the path
     * and file modes always build an absolute URL.
     */
    public function generateUrlFunction(string $routeId, array $params, int $referenceType = UrlGeneratorInterface::ABSOLUTE_URL): string
    {
        if (!$this->getRequest() instanceof Request) {
            // Symfony route (profiler)
            return '';
        }
        $defaultRouter = $this->getDefaultRouterId();
        $path = $params['path'] ?? null;
        $current = $params['router'] ?? false;
        $routerId = $params['router'] ?? $defaultRouter;
        $baseUrl = $params['base_url'] ?? null;
        $file = $params['file'] ?? null;

        if ($current) {
            $path = $this->getRequest()->getPathInfo();
            unset($params['current']); // Delete the current param, so it isn't included in the url

            // build the query variables
            $params = array_merge(
                $this->getRequest()->query->all(),
                $params
            );
        }

        if ($routerId !== null) {
            $finalRouterId = 'router.'.$routerId;

            // test if the router exists
            if (!$this->container->has($finalRouterId)) {
                throw new \InvalidArgumentException(
                    'The router "'.$finalRouterId.'" not found.'
                );
            }
            // get url by router and id
            /** @var Router $router */
            $router = $this->container->get($finalRouterId);

            $url = $router->generate(
                $routeId,
                $this->getArgsFromParam($params, ['route_id', 'router', 'base_url']),
                $referenceType
            );
        } else {
            if ($file !== null) {
                $path = $file;
                $mode = URL::PATH_TO_FILE;
            } elseif ($path !== null) {
                $mode = URL::WITH_INDEX_PAGE;
            } else {
                throw new \InvalidArgumentException(
                    "Please specify either 'path', 'file' or router and route_id on parameters in 'url' function."
                );
            }

            $excludeParams = $this->resolvePath($params, $path);

            $url = URL::getInstance()->absoluteUrl(
                $path,
                $this->getArgsFromParam($params, array_merge(['noamp', 'path', 'file', 'target', 'base_url'], $excludeParams)),
                $mode,
                $baseUrl
            );

            $request = $this->getRequest();
            $requestedLangCodeOrLocale = $params['lang'] ?? null;
            $view = $request->attributes->get('_view', null);
            $viewId = $view === null ? null : $request->query->get($view.'_id', null);

            if (null !== $requestedLangCodeOrLocale) {
                if (\strlen($requestedLangCodeOrLocale) > 2) {
                    $lang = LangQuery::create()->findOneByLocale($requestedLangCodeOrLocale);
                } else {
                    $lang = LangQuery::create()->findOneByCode($requestedLangCodeOrLocale);
                }
                if (null === $lang) {
                    throw new \InvalidArgumentException(
                        "The lang code or locale '$requestedLangCodeOrLocale' does not exist."
                    );
                }

                if (!Request::$isAdminEnv && ConfigQuery::isMultiDomainActivated()) {
                    $urlRewrite = RewritingUrlQuery::create()
                        ->filterByView($view)
                        ->filterByViewId($viewId)
                        ->filterByViewLocale($lang->getLocale())
                        ->findOneByRedirected(null)
                    ;

                    $path = '';
                    if (null !== $urlRewrite) {
                        $path = '/'.$urlRewrite->getUrl();
                    }
                    $url = rtrim($lang->getUrl(), '/').$request->getBaseUrl().$path;
                }
            }
        }

        return $url;
    }

    /**
     * The URL of a route of a Thelia router, made of the given parameters alone: unlike
     * generateUrlFunction(), it never takes the ones of the current request with them.
     *
     * @param array<string, mixed> $params
     */
    public function generateRouteUrl(string $routeId, array $params, int $referenceType = UrlGeneratorInterface::ABSOLUTE_URL): string
    {
        if (!$this->getRequest() instanceof Request) {
            return '';
        }

        $routerId = 'router.'.($params['router'] ?? $this->getDefaultRouterId());

        if (!$this->container->has($routerId)) {
            throw new \InvalidArgumentException('The router "'.$routerId.'" not found.');
        }

        if (isset($params['router'])) {
            unset($params['current']);
        }

        /** @var Router $router */
        $router = $this->container->get($routerId);

        return $router->generate($routeId, $this->getArgsFromParam($params, ['route_id', 'router', 'base_url']), $referenceType);
    }

    /**
     * The router of the current page. fromAdmin()/fromFront() rely on Request::$controllerType,
     * which is never populated automatically.
     */
    private function getDefaultRouterId(): string
    {
        // Decoded, as the router reads it; a front page such as "/administrative-fees.html" is not one of the back office.
        $currentPath = rawurldecode($this->getRequest()->getPathInfo());

        return '/admin' === $currentPath || str_starts_with($currentPath, '/admin/') ? 'admin' : 'front';
    }

    /**
     * Build an absolute URL from a raw path, the CLI-safe counterpart of the Smarty {url path=...} plugin.
     *
     * Unlike generateUrlFunction(), this never touches the current Request nor a named router: it relies
     * only on URL::getInstance()->absoluteUrl() (which uses the configured request context host + url_site),
     * so it works when a mail or PDF is rendered outside an HTTP request (worker, cron, console).
     * %placeholders in the path are substituted from $params, remaining params become the query string.
     *
     * @param array<string, mixed> $params
     */
    public function generateFromPath(string $path, array $params = []): string
    {
        $file = $params['file'] ?? null;
        $baseUrl = $params['base_url'] ?? null;

        if ($file !== null) {
            $path = (string) $file;
            $mode = URL::PATH_TO_FILE;
        } else {
            $mode = URL::WITH_INDEX_PAGE;
        }

        $excludeParams = $this->resolvePath($params, $path);

        return URL::getInstance()->absoluteUrl(
            $path,
            $this->getArgsFromParam($params, array_merge(['noamp', 'path', 'file', 'target', 'base_url'], $excludeParams)),
            $mode,
            $baseUrl
        );
    }

    protected function resolvePath(array &$params, &$path): array
    {
        $placeholder = [];

        foreach ($params as $key => $value) {
            if (str_contains($path, "%$key")) {
                $placeholder["%$key"] = $this->theliaEscape($value);
                unset($params[$key]);
            }
        }

        $path = strtr($path, $placeholder);
        $keys = array_keys($placeholder);
        array_walk($keys, static function (&$item, $key): void {
            $item = str_replace('%', '', $item);
        });

        return $keys;
    }

    private function getArgsFromParam(array $params, array $exclude = []): array
    {
        $pairs = [];

        foreach ($params as $name => $value) {
            if (\in_array($name, $exclude, true)) {
                continue;
            }

            $pairs[$name] = $value;
        }

        return $pairs;
    }

    protected function getRequest(): \Symfony\Component\HttpFoundation\Request
    {
        return $this->requestStack->getCurrentRequest();
    }

    protected function getSession(): ?SessionInterface
    {
        return $this->getRequest()?->getSession();
    }

    private function theliaEscape($content)
    {
        if (\is_scalar($content)) {
            return htmlspecialchars($content, \ENT_QUOTES, 'UTF-8');
        }

        return $content;
    }
}
