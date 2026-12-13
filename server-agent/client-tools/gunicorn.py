"""Require the account-specific assertion supplied by the authenticated gateway."""
import hmac

_asdig_expected_token = '0000000000000000000000000000000000000000000000000000000000000000'
_asdig_account = 'account-placeholder@example.invalid'


def post_worker_init(worker):
    if _asdig_expected_token == '0' * 64:
        raise RuntimeError('Missing account assertion')
    application = worker.wsgi

    def with_asdig_identity(environ, start_response):
        token = environ.pop('HTTP_X_ASDIG_PGADMIN_ASSERTION', '')
        for header in ['REMOTE_USER', 'HTTP_REMOTE_USER', 'HTTP_X_FORWARDED_USER']:
            environ.pop(header, None)
        if not isinstance(token, str) or not token.isascii() or not hmac.compare_digest(token, _asdig_expected_token):
            start_response('403 Forbidden', [('Content-Type', 'text/plain'), ('Cache-Control', 'no-store')])
            return [b'Open pgAdmin from your client Database Tools page.']
        environ['REMOTE_USER'] = _asdig_account
        return application(environ, start_response)

    worker.wsgi = with_asdig_identity
