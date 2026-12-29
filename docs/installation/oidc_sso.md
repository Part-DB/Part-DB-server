---
title: Single Sign-On via OpenID Connect (OIDC)
layout: default
parent: Installation
nav_order: 13
---

# Single Sign-On via OpenID Connect (OIDC)

Part-DB supports Single Sign-On via OpenID Connect. This is the recommended SSO method, as the support for
[SAML]({% link installation/saml_sso.md %}) might be discontinued in a future version of Part-DB.
This means that you can use an existing identity provider like [Keycloak](https://www.keycloak.org/),
[Authentik](https://goauthentik.io/) or [Authelia](https://www.authelia.com/) to log in to Part-DB. OIDC is easier to set
up than SAML, as no certificates have to be exchanged.

{: .important }
> Use either SAML or OIDC, but not both at the same time. Part-DB does not distinguish between SAML and OIDC users, they
> are all just SSO users. If both are enabled, no login via SSO is possible, and the login page shows
> a warning.

{: .important }
> Part-DB associates its users with the users of the identity provider by their username. If the username changes, a new
> Part-DB user is created. An admin can rename the user in Part-DB, to match the new username.
>
> For the same reason, usernames must be unique, and **users must not be able to change their username at the identity
> provider themselves**. Otherwise, they could take over the account of another SSO user.

## Configure the identity provider

Create a new client (often also called application) for Part-DB in your identity provider, with the following settings:

* Client type: confidential (the client has a secret), using the authorization code flow (called `Standard flow` in
  Keycloak)
* Client authentication method (if configurable): `client_secret_basic`
* Redirect URI: `https://partdb.yourdomain.invalid/oidc/callback`
* Post logout redirect URI: `https://partdb.yourdomain.invalid/`
* ID token signature: an asymmetric algorithm like `RS256`, `PS256` or `ES256`. `HS256` is not supported (in Authentik, you
  have to select a signing key for that).

PKCE (with method `S256`) is always used by Part-DB, so you can enforce it if your provider supports that.

For example, in Keycloak go to the `Clients` page and click on `Create client`. Select `OpenID Connect` as type, enter
`partdb` as client ID, and enable `Client authentication` and `Standard flow` on the next page. Afterward, enter the URIs
from above. The client secret is shown in the `Credentials` tab.

## Configure Part-DB

Set the following environment variables in the `.env.local` file (or the `docker-compose.yaml`):

```
OIDC_ENABLED=1
OIDC_ISSUER="https://idp.yourdomain.invalid/realms/master"
OIDC_CLIENT_ID="partdb"
OIDC_CLIENT_SECRET="the secret of the client"
```

`OIDC_ISSUER` is the issuer URL of your identity provider. If you add `/.well-known/openid-configuration` to it, you must
get a JSON document, whose `issuer` field contains the same URL. All other information (like the endpoints and keys) is
read from this document. The issuer must use HTTPS (except for `localhost`), and it must be reachable from the Part-DB
server.

If the login and logout pages of the provider are on another domain than the issuer (e.g. for AWS Cognito), set
`OIDC_LOGIN_URL` to the URL of the login page. Otherwise, Part-DB blocks the redirect to it with an `Invalid Redirect Given`
error.

Afterward, a button to log in via SSO is shown on the login page of Part-DB.

### User information

On the first login, a new user is created in Part-DB. The following claims from the userinfo endpoint or the ID token
of the provider are used to fill out the user information, and are updated on every login. If a claim is contained in
both, the value from the userinfo endpoint is used. They are normally provided, if the scopes `profile`
and `email` are requested (which is the default, see `OIDC_SCOPES`):

| Claim                                             | Part-DB user field                                            |
|---------------------------------------------------|---------------------------------------------------------------|
| `preferred_username` (see `OIDC_USERNAME_CLAIM`)  | username                                                      |
| `email`                                           | email                                                         |
| `given_name`                                      | first name                                                    |
| `family_name`                                     | last name                                                     |
| `department`                                      | department (not a standard claim, has to be configured)       |
| `groups` (see `OIDC_ROLES_CLAIM`)                 | group (determined by the `OIDC_ROLE_MAPPING`, see below)      |

If your provider does not support `preferred_username`, you can use another claim like `email` or `sub` as username via
`OIDC_USERNAME_CLAIM`.

### Map roles to Part-DB groups

The roles or groups of a user at the identity provider can be mapped to Part-DB groups, to assign permissions
automatically. This works in the same way as [for SAML]({% link installation/saml_sso.md %}#map-saml-roles-to-part-db-groups):

```
OIDC_ROLE_MAPPING='{"admin": 1, "editor": 3, "*": 2}'
```

The first matching role is used, so the order is important. `*` matches all users which have no other matching role.

The roles have to be contained in the claim configured by `OIDC_ROLES_CLAIM` (`groups` by default), either as a list or as
a single string. The claim must be on the top level of the ID token or the response of the userinfo
endpoint. Some providers require an additional scope for it, which you can add to `OIDC_SCOPES` (e.g.
`OIDC_SCOPES="openid profile email groups"`).

In Keycloak, you have to add a mapper to the `partdb-dedicated` client scope. Choose `Group Membership` (and disable
`Full group path`) or `User Client Role`/`User Realm Role`, set `Token Claim Name` to `groups` and enable `Add to userinfo`
or `Add to ID token`.

For Zitadel, set `OIDC_ROLES_CLAIM="urn:zitadel:iam:org:project:<project ID>:roles"` (or
`urn:zitadel:iam:org:project:roles`), and enable that the roles are returned on authentication in the settings of the
project. The keys of the roles are used in the mapping, no matter which organization has granted them.

By default, the group is updated on every login. Set `OIDC_UPDATE_GROUP_ON_LOGIN` to `0`, if the group should only be
assigned on the first login.

## Microsoft Entra ID

Create a new app registration in the Entra admin center, with accounts from your own organization only (single tenant):

* Add a platform of type `Web`, with the redirect URIs `https://partdb.yourdomain.invalid/oidc/callback` and
  `https://partdb.yourdomain.invalid/` (the second one is required for the logout)
* Create a client secret under `Certificates & secrets`, and copy its value (not its ID). It expires after some time and
  has to be renewed then.

```
OIDC_ENABLED=1
OIDC_ISSUER="https://login.microsoftonline.com/<Directory (tenant) ID>/v2.0"
OIDC_CLIENT_ID="<Application (client) ID>"
OIDC_CLIENT_SECRET="<Value of the client secret>"
```

The tenant ID is required in the issuer, `common` or `organizations` do not work. The username in Part-DB is the
`preferred_username`, which normally is the user principal name (e.g. `user@yourdomain.invalid`).

By default, all users of your tenant can log in to Part-DB. To restrict this, enable `Assignment required` in the
properties of the corresponding enterprise application, and assign the allowed users or groups to it.

To map users to Part-DB groups, there are two possibilities:

* **App roles** (recommended): Create app roles in the app registration, and assign them to users or groups in the
  enterprise application. Set `OIDC_ROLES_CLAIM="roles"`, and use the values of the roles in the mapping, e.g.
  `OIDC_ROLE_MAPPING='{"admin": 1, "*": 2}'`.
* **Groups**: Add a groups claim to the ID token under `Token configuration`. The claim contains the object IDs of the
  groups by default, so you have to use them in the mapping, e.g.
  `OIDC_ROLE_MAPPING='{"9f3c1a52-0000-0000-0000-000000000000": 1, "*": 2}'`. Choose `Groups assigned to the application`
  if possible: Entra ID leaves out the groups completely if a user is in more than 200 of them, and Part-DB then
  handles the user as if they had no group.

## Use OIDC login for existing users

For security reasons, it is not possible to log in as a local user via SSO (and vice versa). You can convert an existing
local user to an SSO user with `php bin/console partdb:user:convert-to-sso-user username`, and back to a local user with
the `--to-local` option. The username must match the one at the identity provider.

{: .important }
> It is recommended that you let the original admin user (ID: 2) be a local user, so you can still log in to Part-DB if
> the identity provider is not available.

### Switch from SAML to OIDC

If you want to switch from SAML to OIDC, you do not have to change your existing SAML users, as long as the usernames stay
the same:

1. Create a client for Part-DB in your identity provider and configure Part-DB, as described above. The claim configured by
   `OIDC_USERNAME_CLAIM` must contain the same usernames as used with SAML.
2. If you use `SAML_ROLE_MAPPING`, copy its value to `OIDC_ROLE_MAPPING`, and ensure that the claim configured by
   `OIDC_ROLES_CLAIM` contains the same roles. Copy the value of `SAML_UPDATE_GROUP_ON_LOGIN` to
   `OIDC_UPDATE_GROUP_ON_LOGIN`, too.
3. Set `SAML_ENABLED` to `0` and `OIDC_ENABLED` to `1`.

## Two-factor authentication and logout

SSO users can not use the two-factor authentication of Part-DB. Configure it in your identity provider instead.

If a sensitive action requires a recent login, the user is sent to the identity provider to authenticate again.
A logout from Part-DB also logs the user out at the identity provider, if it supports this.

## Identity providers with a certificate from an internal CA

Part-DB connects to the identity provider directly, and therefore has to trust its certificate. If it was issued by your
own certificate authority (CA), add the CA to the trusted certificates of the system Part-DB is running on.

On Debian and Ubuntu, copy the certificate of the CA in PEM format to `/usr/local/share/ca-certificates/my-ca.crt` (the
file must end with `.crt`), run `sudo update-ca-certificates`, and restart the webserver or PHP-FPM.

For Docker, do this on the Docker host (if it is running Debian or Ubuntu), and mount the resulting file, which contains
your CA and all public ones, into the container:

```yaml
    volumes:
      - /etc/ssl/certs/ca-certificates.crt:/etc/ssl/certs/ca-certificates.crt:ro
```

Afterward, recreate the container. This is also required whenever the certificates on the host are updated.

## OIDC behind a reverse proxy

If you are running Part-DB behind a reverse proxy, configure the `TRUSTED_PROXIES` environment and other reverse proxy
settings as described in the [reverse proxy guide]({% link installation/reverse-proxy.md %}). Otherwise, Part-DB sends a
wrong redirect URI (e.g. with `http://`) to the identity provider, which then rejects the login.
