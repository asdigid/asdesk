<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

class WorkspaceRequestForgery extends PreventRequestForgery
{
    protected function newCookie($request, $config): Cookie
    {
        $cookie = parent::newCookie($request, $config);
        if ($request->attributes->get('asdig_session_scope') !== 'customer') return $cookie;
        // Construct before EncryptCookies encrypts the response so its name prefix is valid.
        return new Cookie(
            'ASDIG-CUSTOMER-XSRF-TOKEN', $cookie->getValue(), $cookie->getExpiresTime(),
            $cookie->getPath(), $cookie->getDomain(), $cookie->isSecure(),
            $cookie->isHttpOnly(), $cookie->isRaw(), $cookie->getSameSite(),
            $cookie->isPartitioned(),
        );
    }
}
