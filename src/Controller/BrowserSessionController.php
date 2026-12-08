<?php

// SPDX-FileCopyrightText: 2026 Kai Ole Hartwig <mail@ole-hartwig.eu>
// SPDX-License-Identifier: MIT

declare(strict_types=1);

namespace Koh\SyliusPoppy\Controller;

use Koh\Poppy\Exception\PoppyError;
use Koh\Poppy\Server\BrowserCookie;
use Koh\Poppy\Server\BrowserSessions;
use Koh\SyliusPoppy\Http\PsrBridge;
use Koh\SyliusPoppy\Poppy\CompanyResolver;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `{web.browser_session_endpoint}` (Poppy 1.0, section 6).
 *
 * GET is step 1: the page with the one-time code and the `__Host-` cookie
 * that ties it to this browser. POST is step 3: the browser submits the code
 * the Personal Agent authorized in step 2, and gets the shop's own cookie for
 * the Session, then a 303 to the home page. Both come from koh/poppy; this
 * controller only sets the cookie.
 *
 * The form is posted from the shop's own page, so the cookie can be
 * SameSite=Lax; it is `__Host-`, Secure and HttpOnly, and never outlives the
 * Session.
 */
final readonly class BrowserSessionController
{
    public const COOKIE = '__Host-koh_poppy_browser';

    public function __construct(
        private CompanyResolver $companies,
        private BrowserCookie $cookie,
        private ShopPages $pages,
        private PsrBridge $bridge,
    ) {}

    public function __invoke(Request $request): Response
    {
        $company = $this->companies->settings()->enabled ? $this->companies->resolve() : null;
        if (null === $company?->server || null === $company->browserSessionEndpoint) {
            throw new NotFoundHttpException();
        }

        $sessions = $company->server->browserSessions($company->browserSessionEndpoint);
        if (!$request->isMethod('POST')) {
            return $this->bridge->response($sessions->page($this->bridge->request($request)));
        }

        try {
            $joined = $sessions->submit($this->bridge->request($request));
        } catch (PoppyError $error) {
            $response = $this->pages->render('@KohSyliusPoppy/shop/error.html.twig', ['message' => $error->getMessage()], 400);
            $response->headers->set('Cache-Control', 'no-store');

            return $response;
        }

        $response = new RedirectResponse($company->url('/'), Response::HTTP_SEE_OTHER);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->clearCookie(BrowserSessions::JOIN_COOKIE, '/', null, true, true, Cookie::SAMESITE_STRICT);
        $response->headers->setCookie(Cookie::create(self::COOKIE)
            ->withValue($this->cookie->value($joined->joinId))
            ->withExpires($joined->expiresAt)
            ->withPath('/')
            ->withSecure(true)
            ->withHttpOnly(true)
            ->withSameSite(Cookie::SAMESITE_LAX));

        return $response;
    }
}
