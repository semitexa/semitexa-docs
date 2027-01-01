---
id: auth/external-sign-in
section: auth
slug: external-sign-in
title: Sign in through GitHub, GitLab or another provider
summary: "People sign in with an account they have elsewhere: install a provider's package, or write an adapter with one class. Only an address the provider has confirmed counts, and an existing account is connected only after its owner proves it is theirs."
order: 31
locale: en
status: published
verified_against: 2026.12.31.2212
keywords:
  - external sign-in
  - OAuth
  - OpenID Connect
  - GitHub
  - GitLab
  - "#[AsExternalSignInProvider]"
  - ExternalSignInProviderInterface
  - ExternalSignIn
  - ExternalAccounts
  - setExternalRedirect()
  - SEMITEXA_OS_EXTERNAL_SIGN_IN_URL
---
# Sign in through GitHub, GitLab or another provider

Three packages share the work, and each knows one thing:

- a provider's package (`semitexa/auth-github`, `semitexa/auth-gitlab`) knows the addresses and the
  answers of its provider;
- `semitexa/auth` runs the sign-in itself: its one-time state, the nonce, the PKCE secret, and that
  only the browser it was begun in can finish it, once and within ten minutes;
- `semitexa/platform-user` knows whose account here the person has.

The framework depends on no provider's package: a project installs the ones it wants.

## With Semitexa OS

1. Install the package: `composer require semitexa/auth-github` or `semitexa/auth-gitlab`.
   The two come out apart from the framework's releases: `composer show --all semitexa/auth-github`
   says whether the package is out yet.
2. Register an OAuth application with the provider. Its callback address is
   `https://<your site>/os/sign-in/github/callback`, or `/os/sign-in/gitlab/callback`.
   On GitLab leave "Confidential" on and tick the scopes `openid` and `email`, and nothing else.
3. Put the keys into `.env`, and the callback address once for all providers, with `{provider}`
   written as it is here:

   ```dotenv
   AUTH_GITHUB_CLIENT_ID=
   AUTH_GITHUB_CLIENT_SECRET=

   AUTH_GITLAB_CLIENT_ID=
   AUTH_GITLAB_CLIENT_SECRET=
   # Only for a GitLab of your own: its address as it calls itself.
   # AUTH_GITLAB_URL=https://git.company.example

   SEMITEXA_OS_EXTERNAL_SIGN_IN_URL=https://<your site>/os/sign-in/{provider}/callback
   ```
4. Run `bin/semitexa orm:sync` for the table of connected accounts and restart the server.
   `bin/semitexa system:doctor` names a setting that is missing.

The sign-in page then has a button for each provider, and Settings has "Ways to sign in". The
sign-up page has the buttons too, while the site takes new accounts: the owner opens that in
Settings, and the default site never does. The buttons are offered on the host of
`SEMITEXA_OS_EXTERNAL_SIGN_IN_URL` only, since a provider sends people back to a registered address
and nowhere else.

## Whose account it is

| The provider says | Here | What happens |
|---|---|---|
| an account that is connected | | signed in |
| an address nobody has | the site takes new accounts | a new account without a password |
| an address nobody has | it does not | nobody is signed in |
| an address of an existing account that may sign in | not connected | the person is asked to prove that the account is theirs |
| an address it has not confirmed | | nobody is signed in |

The same address is never enough to connect an account. Otherwise whoever has an account with that
address at the provider, now or one day, would be let in here. The person gives the password of the
account and says yes. An account without a password is proven by signing in to it once more, in the
same browser, through a provider it is connected to. Where there is a password, that is not enough:
a provider may let a browser through without asking anybody. Adding a provider in Settings asks for
the same proof: a session left open must not be enough to let somebody else in for good. The owner
of the account is told by mail.

A connection ends when the person takes it away, when a password is set without the old one (a
reset, or an operator) and when the account is switched off or deleted. The only way in to an account without a password cannot be taken away.

An own GitLab server is trusted as far as its administrator is: they decide which addresses it calls
confirmed. What it says about an address still connects nothing by itself. Where your site takes new
accounts, though, it can make one with an address that is not that person's, so let the server
confirm the addresses of its users.

## Another provider

An adapter is one class. It says where to send the browser, and who came back:

```php
use Semitexa\Auth\Application\Service\IdToken;
use Semitexa\Auth\Application\Service\ProviderCall;
use Semitexa\Auth\Attribute\AsExternalSignInProvider;
use Semitexa\Auth\Domain\Contract\ExternalSignInProviderInterface;
use Semitexa\Auth\Domain\Model\ExternalIdentity;
use Semitexa\Auth\Domain\Model\ExternalSignInAttempt;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\Config;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Http\Client\HttpClientInterface;

#[AsService]
#[AsExternalSignInProvider]
final class AcmeSignIn implements ExternalSignInProviderInterface
{
    #[Config(env: 'ACME_CLIENT_ID', default: '')]
    protected string $clientId = '';

    #[Config(env: 'ACME_CLIENT_SECRET', default: '')]
    protected string $clientSecret = '';

    #[InjectAsReadonly]
    protected HttpClientInterface $http;

    public function id(): string { return 'acme'; }

    public function name(): string { return 'Acme'; }

    public function isConfigured(): bool { return $this->clientId !== '' && $this->clientSecret !== ''; }

    public function authorizationUrl(ExternalSignInAttempt $attempt): string
    {
        return 'https://acme.example/authorize?' . http_build_query([
            'client_id' => $this->clientId,
            'redirect_uri' => $attempt->redirectUri,
            'response_type' => 'code',
            'scope' => 'openid email',
            'state' => $attempt->state,
            'nonce' => $attempt->nonce,
            'code_challenge' => $attempt->challenge(),
            'code_challenge_method' => 'S256',
        ]);
    }

    public function identify(#[\SensitiveParameter] string $code, ExternalSignInAttempt $attempt): ExternalIdentity
    {
        $answer = ProviderCall::token($this->http, 'https://acme.example/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'code' => $code,
            'redirect_uri' => $attempt->redirectUri,
            'code_verifier' => $attempt->verifier,
        ]);
        $token = is_string($answer['id_token'] ?? null) ? $answer['id_token'] : '';
        // Issuer, audience, nonce and expiry. Only for a token that came straight from the provider like this one.
        $claims = IdToken::claims($token, ['https://acme.example'], $this->clientId, $attempt);

        return new ExternalIdentity(
            $this->id(),
            'https://acme.example',
            $claims['sub'],
            is_string($claims['email'] ?? null) ? $claims['email'] : '',
            ($claims['email_verified'] ?? null) === true,
            is_string($claims['name'] ?? null) ? $claims['name'] : '',
        );
    }
}
```

- `id()` stays the same for good, as it is in the callback's address: small letters, digits and hyphens,
  a letter first, at most 32 characters.
- Ask for who the person is and for their address, and for nothing else.
- `$subject` is the person's own id at the provider. A login name or an address can become somebody
  else's.
- `ExternalIdentity` cannot be made of an address that the provider has not confirmed.
- Keep no access token, and repeat `#[\SensitiveParameter]`: PHP takes it from your method, not from
  the interface's.

## Pages of your own

Without Semitexa OS a project writes the two routes itself: one that sends the browser away, and the
callback.

```php
// The way there. The address is your configuration's: never made of the request's Host header.
$away = $this->signIn->begin($this->session, 'github', 'https://example.com/sign-in/github/callback');

return $resource->setExternalRedirect($away);
```

```php
// The way back.
try {
    $identity = $this->signIn->finish($this->session, 'github', $payload->getState(), $payload->getCode(), $payload->getError());
} catch (ExternalSignInException $e) {
    // $e->why has a case for each sentence a person may need: cancelled, expired, no verified address, …
    return $this->refused($resource, $e->why);
}

// $site is the tenant of this request, or null. registerAt is the id of the site a new account is made on; null makes none.
$entry = $this->accounts->enter($this->session, $identity, $site, registerAt: null);
```

`begin()` throws the same exception, for a provider that is not set up here, for example.

The callback is a public `GET` route with `state`, `code` and `error`, each `''` by default. Do not
mark the parameters of their setters with `#[\SensitiveParameter]`: the framework takes such a value
from a request's body only, and these come in the address.

`$this->signIn` is `ExternalSignIn`, `$this->accounts` is `ExternalAccounts`, `$this->session` the
request's session.

- `$entry->letIn()` is the account to sign in, or null. Then `$entry->outcome` says why:
  `ToConfirm` sends the person to your page that asks, and the others sign nobody in.
- The page that asks shows `waiting($session)` and calls
  `confirm($session, $site, $signedIn, $password)`, where `$signedIn` is whoever is signed in in that
  session now, or null.
- After every sign-in of yours call `$session->regenerate()`, then `proven($session, $user)` if the
  person has just given the password, and the page need not ask for it again, or
  `arrived($session, $user)` if they came any other way. If `waiting($session)` is not null then, send
  the person to the page that asks.
- Call `forget($session)` when a session ends.
- Limit how often each of these pages may be asked, as on your sign-in page.

`setExternalRedirect()` sends the browser to a site your code or configuration names. `setRedirect()`
answers `/` for a host it does not know.
