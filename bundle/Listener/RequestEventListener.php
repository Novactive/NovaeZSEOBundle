<?php

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Listener;

use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Core\MVC\Symfony\SiteAccess;
use Ibexa\Core\MVC\Symfony\SiteAccess\URILexer;
use Novactive\Bundle\eZSEOBundle\Core\URLWildcard\URLWildcardMatcher;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\RouterInterface;

class RequestEventListener implements EventSubscriberInterface
{
    public function __construct(
        protected URLWildcardMatcher $matcher,
        protected ConfigResolverInterface $configResolver,
        protected RouterInterface $router,
        protected $defaultSiteAccess,
        protected ?LoggerInterface $logger = null
    ) {
        $this->configResolver = $configResolver;
        $this->defaultSiteAccess = $defaultSiteAccess;
        $this->router = $router;
        $this->logger = $logger;
    }

    public static function getSubscribedEvents()
    {
        return [
            KernelEvents::REQUEST => [
                ['onKernelRequest', 1000],
            ],
        ];
    }

    public function onKernelRequest(RequestEvent $event)
    {
        if (HttpKernelInterface::MAIN_REQUEST !== $event->getRequestType()) {
            return;
        }

        $request = $event->getRequest();

        // Only page requests are redirected. The reverse proxy's own sub-requests (e.g. the user context hash,
        // sent with the site host) must not be answered by a host wildcard (https://host*).
        if (!$this->acceptsHtml($request)) {
            return;
        }

        $match = $this->matcher->matchRequest($request);
        if (null === $match) {
            return;
        }

        if ($match->redirect) {
            $this->onKernelRequestRedirect($event, $request, $match->destinationUrl, !$match->absolute);
        } else {
            $this->onKernelRequestForward($event, $request, $match->destinationUrl);
        }
    }

    /**
     * No Accept header, or one that accepts HTML (browsers) or anything (curl, crawlers).
     */
    private function acceptsHtml(Request $request): bool
    {
        $accepted = $request->getAcceptableContentTypes();
        if ([] === $accepted) {
            return true;
        }

        return [] !== array_intersect($accepted, ['text/html', 'application/xhtml+xml', 'text/*', '*/*']);
    }

    protected function onKernelRequestForward(RequestEvent $event, Request $request, string $destinationUrl)
    {
        $request->attributes->remove('needsForward');
        $forwardRequest = Request::create(
            $destinationUrl,
            $request->getMethod(),
            'POST' === $request->getMethod() ? $request->request->all() : $request->query->all(),
            $request->cookies->all(),
            $request->files->all(),
            $request->server->all(),
            $request->getContent()
        );

        if ($request->attributes->has('forwardRequestHeaders')) {
            foreach ($request->attributes->get('forwardRequestHeaders') as $headerName => $headerValue) {
                $forwardRequest->headers->set($headerName, $headerValue);
            }
            $request->attributes->remove('forwardRequestHeaders');
        }

        $forwardRequest->attributes->add($request->attributes->all());

        // Not forcing HttpKernelInterface::SUB_REQUEST on purpose since we're very early here
        // and we need to bootstrap essential stuff like sessions.
        $event->setResponse($event->getKernel()->handle($forwardRequest));
        $event->stopPropagation();

        if (isset($this->logger)) {
            $this->logger->info(
                "URLAlias made request to be forwarded to $destinationUrl",
                ['pathinfo' => $request->getPathInfo()]
            );
        }
    }

    /**
     * Checks if the request needs to be redirected and return a RedirectResponse in such case.
     *
     * Note: The event propagation will be stopped to ensure that no response can be set later
     * and override the redirection.
     *
     * @see \Ibexa\Core\MVC\Symfony\Routing\UrlAliasRouter
     */
    protected function onKernelRequestRedirect(
        RequestEvent $event,
        Request $request,
        string $destinationUrl,
        bool $prependSiteaccessOnRedirect = true
    ) {
        $siteaccess = $request->attributes->get('siteaccess');
        if (
            $prependSiteaccessOnRedirect &&
            $siteaccess instanceof SiteAccess &&
            $siteaccess->matcher instanceof URILexer
        ) {
            $destinationUrl = $siteaccess->matcher->analyseLink($destinationUrl);
        }

        $headers = [];
        if ($request->attributes->has('locationId')) {
            $headers['X-Location-Id'] = $request->attributes->get('locationId');
        }
        $event->setResponse(
            new RedirectResponse(
                $destinationUrl,
                301,
                $headers
            )
        );
        $event->stopPropagation();

        if (isset($this->logger)) {
            $this->logger->info(
                "URLAlias made request to be redirected to $destinationUrl",
                ['pathinfo' => $request->getPathInfo()]
            );
        }
    }
}
