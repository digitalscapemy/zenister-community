# Connectors: setting up the developer app for each platform

A self-hosted Zenister has no platform apps of its own. For every platform you
want, you create a developer app in that platform's console, paste its
credentials into `/admin` → Connectors, and switch the connector on. This page
says what each platform needs.

Be realistic about the effort. Some platforms (Bluesky, Mastodon, Telegram,
WordPress) need no review at all. Others (Meta, TikTok, LinkedIn, Google, X)
let your app work for your own accounts or a short list of testers, but before
anyone else can connect they want App Review, business verification, an audit,
a paid API tier, or an access request. That can take weeks and is sometimes
refused. The platform rules below are a summary written in December 2026.
Platforms change them often, so always check the official docs linked in each
section.

## Summary

| Platform | Auth | Needs review before other users can connect? | Notes |
| --- | --- | --- | --- |
| Facebook | OAuth 2.0 (Meta app) | Yes: App Review (advanced access) and business verification | Pages only. Works for app admins, developers and testers in development mode |
| Instagram | OAuth 2.0 (Instagram Login, Meta app) | Yes: App Review and business verification | Professional accounts (Business or Creator) |
| Threads | OAuth 2.0 (Meta app, Threads product) | Yes: App Review | Works for Threads testers added to the app |
| TikTok | OAuth 2.0 | Yes: app review for Login Kit / Content Posting, then an audit for public posts | Unaudited apps can only post "Only me" (private) |
| X | OAuth 2.0 + PKCE | No review, but posting needs a paid API access level | Reading mentions and DMs is not in the free tier |
| Bluesky | Handle + app password | No | No developer app at all |
| Mastodon | OAuth per server, registered automatically | No | No credentials to enter |
| Telegram | Shared bot + one-time code | No | One bot from @BotFather |
| Pinterest | OAuth 2.0 | Yes: Trial access first, Standard access for full use | No inbox |
| LinkedIn | OAuth 2.0 | Yes for Company Pages: Community Management API approval | Personal profiles work with self-serve products |
| YouTube | OAuth 2.0 (Google) | Yes: Google OAuth verification; quota increase for volume | Default quota is 10,000 units per day per project |
| Google Business | OAuth 2.0 (Google) | Yes: Business Profile API access request, plus OAuth verification | The APIs do nothing until Google approves the project |
| Tumblr | OAuth 2.0 | No formal review | Publish only |
| WordPress | Application password | No | Self-hosted WordPress 5.6 or later |

## How the Connectors screen works

Each platform in `/admin` → Connectors has three parts:

- **App credentials**: the fields listed in each section below. Secrets are
  stored encrypted and never shown again; leaving a secret blank on a later save
  keeps the stored value. A connector cannot be switched on until every
  required field is filled in.
- **Setup**: values to copy into the platform's console. This always includes
  the redirect (callback) URL for OAuth platforms, the webhook URL where the
  platform has one, the scopes per capability, and a link to the developer
  console.
- **Switches**: `Connector enabled`, one toggle per capability the platform
  supports (`Publish`, `Inbox`, `Insights`), an `App review status` and notes
  for platforms that need review (for your own tracking only), and an optional
  `API version` to pin, for example a Graph API version.

Things that apply to every OAuth platform:

- **Redirect URL.** The pattern is `https://your-domain/connect/{platform}/callback`,
  built from `APP_URL`. Set `APP_URL` to your public HTTPS address (no trailing
  slash) before you copy it, and register it exactly as shown. Most platforms
  refuse `http://` redirect URLs other than `localhost`.
- **Scopes are requested automatically.** When someone connects, Zenister asks
  for the scopes of every capability you have switched on for that platform,
  not all of them. Switching off `Inbox` and `Insights` means fewer permissions
  to get approved. This is a reasonable way to start: get publishing through
  review first, then add the rest.
- **Webhook URLs** look like `https://your-domain/webhooks/platform/{platform}/{app}`,
  where `{app}` is Zenister's own ID for the saved app (not the platform's app
  ID). The URL only appears after you have saved the credentials once.

---

## Facebook

**What Zenister does:** publish to Facebook Pages, inbox (Page post comments
and Messenger conversations), insights.

**Auth:** OAuth 2.0 with a Meta app. Fields in `/admin`:

- `App ID` (required)
- `App secret` (required)
- `Login configuration ID` (optional): only for apps that use Facebook Login
  for Business. When it is set, Zenister sends the `config_id` and no `scope`
  parameter, so the permissions come from that configuration. It must then
  contain the permissions listed below.
- `Webhook verify token` (optional): any random string. Enter the same string
  in the Webhooks product of the Meta app. Without it the inbox is polled
  instead of pushed.

**Redirect URL:** `https://your-domain/connect/facebook/callback` (add it to
the Facebook Login "Valid OAuth Redirect URIs").

**Webhook URL:** `https://your-domain/webhooks/platform/facebook/{app}`, shown
in `/admin` after the first save. Subscribe the Page object; Zenister
subscribes each connected Page to the `feed` and `messages` fields.

**Scopes:**

| Capability | Scopes |
| --- | --- |
| Publish | `pages_show_list`, `pages_manage_posts`, `pages_read_engagement`, `business_management` |
| Inbox | `pages_manage_engagement`, `pages_read_user_content`, `pages_manage_metadata`, `pages_messaging` |
| Insights | `read_insights` |

**Where:** [Meta for Developers → My Apps](https://developers.facebook.com/apps).
Create a Business-type app and add Facebook Login (or Facebook Login for
Business) and Webhooks.

**Review reality:** In development mode the app works only for people with a
role on the app (admins, developers, testers), with standard access. For any
other Page owner to connect, each permission above needs advanced access
through App Review, and Meta requires business verification of the business
that owns the app. Review asks for a screencast of each permission in use and
a public privacy policy URL. Expect several rounds.
Docs: [App Review](https://developers.facebook.com/docs/resp-plat-initiatives/individual-processes/app-review),
[access levels](https://developers.facebook.com/docs/graph-api/overview/access-levels),
[business verification](https://developers.facebook.com/docs/development/release/business-verification).

**Works for your own accounts without review:** yes, for Pages you manage with
a Facebook account that has a role on the app.

## Instagram

**What Zenister does:** publish (one photo, a carousel of 2 to 20 photos and
videos, a video as a Reel), inbox (comments and direct messages), insights.
Stories are not built.

**Auth:** OAuth 2.0 with Instagram Login (the "Instagram API with Instagram
Login"), so no Facebook Page is needed. Fields in `/admin`:

- `Instagram app ID` (required): from the Instagram product of the Meta app,
  not the Meta app ID.
- `Instagram app secret` (required)
- `Webhook verify token` (optional): any random string, entered again in the
  Instagram webhooks of the Meta app. Without it the inbox is polled.

**Redirect URL:** `https://your-domain/connect/instagram/callback` (add it to
the Instagram Login settings of the Instagram product).

**Webhook URL:** `https://your-domain/webhooks/platform/instagram/{app}`, shown
after the first save. Zenister subscribes each account to the `comments` and
`messages` fields.

**Scopes:**

| Capability | Scopes |
| --- | --- |
| Publish | `instagram_business_basic`, `instagram_business_content_publish` |
| Inbox | `instagram_business_manage_comments`, `instagram_business_manage_messages` |
| Insights | `instagram_business_manage_insights` |

**Where:** [Meta for Developers → My Apps](https://developers.facebook.com/apps),
then add the Instagram product and set up Instagram Login. You can use the same
Meta app as Facebook.

**Media must be public:** Instagram fetches each photo and video from a public
URL. Your media storage (local disk behind your domain, or S3/R2 with a public
URL) has to be reachable from the internet.

**Review reality:** Same as Facebook: only Instagram accounts added as testers
on the app can connect until the permissions have advanced access through App
Review, and business verification is required.
Docs: [Instagram Platform](https://developers.facebook.com/docs/instagram-platform/instagram-api-with-instagram-login).

**Works for your own accounts without review:** yes, for professional accounts
added as Instagram testers on the app (the tester has to accept the invite).

## Threads

**What Zenister does:** publish (and delete), inbox (replies under the
account's posts, mentions), insights.

**Auth:** OAuth 2.0 with the Threads product of a Meta app. Fields in `/admin`:

- `Threads app ID` (required): from the Threads product, not the Meta app ID.
- `Threads app secret` (required)

**Redirect URL:** `https://your-domain/connect/threads/callback`.

**Scopes:**

| Capability | Scopes |
| --- | --- |
| Publish | `threads_basic`, `threads_content_publish`, `threads_delete` |
| Inbox | `threads_read_replies`, `threads_manage_replies`, `threads_manage_mentions` |
| Insights | `threads_manage_insights` |

`threads_delete` is optional: an account connected without it still publishes,
only deleting from Zenister is refused.

**Where:** [Meta for Developers → My Apps](https://developers.facebook.com/apps),
create an app with the Threads use case.

**Review reality:** Threads testers added to the app can connect in
development. Everyone else needs the permissions approved through App Review.
Docs: [Threads API](https://developers.facebook.com/docs/threads).

**Works for your own accounts without review:** yes, as a Threads tester on the
app.

## TikTok

**What Zenister does:** publish (videos and photo posts, direct post) and
insights. No inbox: TikTok comments are only readable through the separate
TikTok Business API.

**Auth:** OAuth 2.0. Fields in `/admin`:

- `Client key` (required)
- `Client secret` (required)
- `This app passed TikTok's audit` (toggle): leave it off until TikTok has
  audited the app. While it is off, Zenister only offers the "Only me"
  (private) visibility, which is all TikTok accepts from an unaudited app.

**Redirect URL:** `https://your-domain/connect/tiktok/callback` (Login Kit
redirect URI).

**Scopes:**

| Capability | Scopes |
| --- | --- |
| Publish | `user.info.basic`, `video.publish`, `video.upload` |
| Insights | `user.info.stats`, `video.list` |

`video.upload` is requested but not needed: Zenister uses direct posting, which
runs on `video.publish`.

**Where:** [TikTok for Developers → Manage apps](https://developers.tiktok.com/apps).
Add Login Kit and the Content Posting API (with Direct Post).

**Review reality:** The app itself has to be submitted and approved before its
products work outside the sandbox. After that, an unaudited app can only post
privately ("Only me"), and TikTok may limit how many accounts can use it. Public
posting needs a separate audit of the Content Posting API integration against
TikTok's content sharing guidelines. Photo posts are pulled by TikTok from your
media URL, and TikTok requires you to verify ownership of that URL's domain or
prefix in the app settings.
Docs: [Content Posting API](https://developers.tiktok.com/doc/content-posting-api-get-started),
[content sharing guidelines](https://developers.tiktok.com/doc/content-sharing-guidelines).

**Works for your own accounts without review:** only in the sandbox with target
users you add, and posts stay private until the audit.

## X

**What Zenister does:** publish (text, up to four images, one GIF or video,
threads, delete), inbox (replies, mentions, direct messages, liking and hiding
replies), insights.

**Auth:** OAuth 2.0 with PKCE, as a confidential client. Fields in `/admin`:

- `OAuth 2.0 client ID` (required)
- `OAuth 2.0 client secret` (required)

**Redirect URL:** `https://your-domain/connect/x/callback` (Callback URI in
the app's User authentication settings; set the app type to "Web App,
Automated App or Bot" and permissions to Read and write, plus Direct messages
if you want the inbox).

**Scopes:**

| Capability | Scopes |
| --- | --- |
| Publish | `tweet.read`, `tweet.write`, `users.read`, `media.write`, `offline.access` |
| Inbox | `like.write`, `tweet.moderate.write`, `dm.read`, `dm.write` |
| Insights | `tweet.read` |

`media.write` is optional: an account connected without it can still post text.

**Where:** [X Developer Portal](https://developer.x.com/en/portal/dashboard).

**Review reality:** X has no app review, but what works depends on the access
level (and price) of your developer account. The free level allows very little
posting and no reading of mentions or direct messages; useful publishing and
the inbox need a paid level or usage-based credits. Check current pricing and
limits before you rely on it.
Docs: [X API](https://docs.x.com/x-api/introduction).

**Works for your own accounts without review:** yes, within the limits of your
access level.

## Bluesky

**What Zenister does:** publish (text with links, up to four images with alt
text, threads), inbox, insights.

**Auth:** The person enters their handle and an app password. Zenister keeps
the session tokens, not the password. No developer app.

Field in `/admin`:

- `Default service URL` (default `https://bsky.social`): the PDS used when a
  handle does not name its own.

**Redirect URL:** none.

**Where:** Each user creates an app password in Bluesky under Settings →
Privacy and security → App passwords.

**Review reality:** none.

## Mastodon

**What Zenister does:** publish (text, up to four images with alt text,
threads), inbox, insights. Works with accounts on any Mastodon server.

**Auth:** OAuth 2.0 with PKCE, per server. There is no central developer app:
Zenister registers an app on each server the first time someone from that
server connects, with the redirect URL `https://your-domain/connect/mastodon/callback`.
Nothing to register by hand.

Fields in `/admin` (both optional):

- `App name` (default `Zenister`): shown on the server's authorization screen.
- `App website`

**Scopes:**

| Capability | Scopes |
| --- | --- |
| Publish | `read:accounts`, `write:statuses`, `write:media` |
| Inbox | `read:notifications`, `read:statuses`, `write:favourites` |
| Insights | `read:statuses` |

**Review reality:** none. Some servers restrict or block apps; that is up to
each server.
Docs: [Mastodon apps API](https://docs.joinmastodon.org/methods/apps/).

## Telegram

**What Zenister does:** publish to channels and groups (text, one photo, video
or GIF, albums of up to 10), inbox (replies to the bot and mentions of it in a
connected group). Comments in a channel's linked discussion group are not read.

**Auth:** One bot shared by every workspace. To connect, a person adds the bot
to their channel or group as an administrator and posts a one-time code there.

Fields in `/admin`:

- `Bot token` (required): from @BotFather.
- `Bot username` (required): without the `@`.
- `Webhook secret token` (optional): any random string; Telegram sends it with
  each update.

**Redirect URL:** none.

**Webhook URL:** `https://your-domain/webhooks/platform/telegram/{app}`. You do
not paste it anywhere: after saving the bot token and webhook secret, run

```bash
php artisan zenister:telegram-webhook
```

(inside the `web` container), which calls Telegram's `setWebhook`. It needs an
HTTPS `APP_URL`. Without a webhook the bot is polled when someone verifies a
connect code, which is enough to connect and publish, but the inbox only works
through the webhook.

**Where:** [@BotFather](https://t.me/BotFather) in Telegram, command
`/newbot`.

**Review reality:** none.

## Pinterest

**What Zenister does:** publish Pins and insights. No inbox: Pinterest has no
comments API.

**Auth:** OAuth 2.0. Fields in `/admin`:

- `App ID` (required)
- `App secret key` (required)

**Redirect URL:** `https://your-domain/connect/pinterest/callback`.

**Scopes:**

| Capability | Scopes |
| --- | --- |
| Publish | `boards:read`, `boards:write`, `pins:read`, `pins:write`, `user_accounts:read` |
| Insights | `pins:read`, `user_accounts:read` |

**Where:** [Pinterest Developers → My apps](https://developers.pinterest.com/apps/).

**Review reality:** A new app gets Trial access after an initial review, with
low rate limits and restrictions on what is created. Standard access needs a
second review with a demo of the integration. Zenister calls the production
API (`api.pinterest.com/v5`), not the sandbox.
Docs: [Pinterest API](https://developers.pinterest.com/docs/getting-started/).

**Works for your own accounts without review:** limited, under Trial access.

## LinkedIn

**What Zenister does:** publish to personal profiles and Company Pages, inbox
(comments on a Page's posts only; LinkedIn does not open personal profile
comments to apps), insights for Pages.

**Auth:** OAuth 2.0. Fields in `/admin`:

- `Client ID` (required)
- `Primary client secret` (required)
- `Company Pages`: "Ask for Company Page access" (default) or "Personal
  profiles only". Choose "Personal profiles only" while the app does not have
  the Community Management API product: LinkedIn refuses the whole sign-in when
  an app asks for a permission it does not have. In that mode Zenister drops
  `w_organization_social`, `rw_organization_admin` and `r_organization_social`
  from the request.

**Redirect URL:** `https://your-domain/connect/linkedin/callback` (Auth tab of
the app, "Authorized redirect URLs").

**Scopes:**

| Capability | Scopes |
| --- | --- |
| Publish | `openid`, `profile`, `w_member_social`, `w_organization_social`, `rw_organization_admin` |
| Inbox | `r_organization_social`, `w_organization_social` |
| Insights | `r_organization_social`, `rw_organization_admin` |

**Where:** [LinkedIn Developers → My apps](https://www.linkedin.com/developers/apps).
The app must be linked to a LinkedIn Company Page, which a Page admin has to
verify.

**Review reality:** Personal profile posting uses self-serve products ("Sign In
with LinkedIn using OpenID Connect" and "Share on LinkedIn"), which any app can
add. Company Pages, Page comments and Page insights need the Community
Management API, which requires an application and approval by LinkedIn
(a registered legal entity, a use-case description, and often a development
tier before production). Many applications are refused.
Docs: [Community Management API](https://learn.microsoft.com/en-us/linkedin/marketing/community-management/community-management-overview).

**Works for your own accounts without review:** personal profile, yes.
Company Pages, no.

## YouTube

**What Zenister does:** publish (video uploads), inbox (comments on the
channel's videos), insights (YouTube Analytics).

**Auth:** OAuth 2.0 with a Google Cloud OAuth client (type "Web application").
Fields in `/admin`:

- `Google OAuth client ID` (required)
- `Google OAuth client secret` (required)

Use a Google client (ideally a Google Cloud project) separate from Google
sign-in and Google Business, so each is verified on its own.

**Redirect URL:** `https://your-domain/connect/youtube/callback` ("Authorized
redirect URIs" of the OAuth client).

**Scopes:**

| Capability | Scopes |
| --- | --- |
| Publish | `https://www.googleapis.com/auth/youtube.upload`, `https://www.googleapis.com/auth/youtube.readonly` |
| Inbox | `https://www.googleapis.com/auth/youtube.force-ssl` |
| Insights | `https://www.googleapis.com/auth/yt-analytics.readonly` |

**Where:** [Google Cloud Console → Credentials](https://console.cloud.google.com/apis/credentials).
Enable the YouTube Data API v3 and, for insights, the YouTube Analytics API in
the same project, and set up the OAuth consent screen.

**Review reality:** These are sensitive scopes. While the consent screen is in
"Testing", only the test users you list can connect, and Google expires their
refresh tokens after about seven days, so channels need reconnecting. For
anyone else the app must pass Google's OAuth verification (verified domain,
privacy policy, a demo video). Separately, every project starts with a default
quota of 10,000 units per day, and each upload costs a large share of it (on
the order of 1,600 units at the time of writing), so only a handful of uploads
per day fit. When the quota runs out Zenister waits until it resets. More quota
needs a quota extension request, which involves a compliance audit of the
integration.
Docs: [OAuth app verification](https://support.google.com/cloud/answer/13463073),
[YouTube quota](https://developers.google.com/youtube/v3/getting-started#quota),
[quota extension](https://support.google.com/youtube/contact/yt_api_form).

**Works for your own accounts without review:** yes, as a test user, with the
seven-day token limit and the default quota.

## Google Business

**What Zenister does:** publish (posts on a location), inbox (reviews of a
location, polled, one owner reply per review), insights (Business Profile
Performance API).

**Auth:** OAuth 2.0 with a Google Cloud OAuth client. Fields in `/admin`:

- `Google OAuth client ID` (required)
- `Google OAuth client secret` (required)

**Redirect URL:** `https://your-domain/connect/google_business/callback`.

**Scopes:** `https://www.googleapis.com/auth/business.manage` for publish,
inbox and insights.

**Where:** [Google Cloud Console → Credentials](https://console.cloud.google.com/apis/credentials).
The APIs Zenister calls are the My Business Account Management API, My Business
Business Information API, Google My Business API (v4, for posts and reviews)
and Business Profile Performance API; enable them once access is granted.

**Review reality:** Google must approve the project for the Business Profile
APIs before they work at all. You submit an access request form for the Cloud
project; until it is approved the quota is 0 and every call fails. Approval
usually expects an established business with a verified Business Profile.
`business.manage` is also a sensitive scope, so the same OAuth verification as
YouTube applies for users outside your test list.
Docs: [Business Profile APIs prerequisites](https://developers.google.com/my-business/content/prereqs).

**Works for your own accounts without review:** no. The API access request has
to be approved first, even for your own locations.

## Tumblr

**What Zenister does:** publish to blogs. No inbox (the API lists notes on a
post but cannot answer a reply) and no insights.

**Auth:** OAuth 2.0. Fields in `/admin`:

- `OAuth consumer key` (required)
- `OAuth consumer secret` (required)

**Redirect URL:** `https://your-domain/connect/tumblr/callback` (the app's
OAuth2 redirect URLs).

**Scopes:** publish: `basic`, `write`, `offline_access`.

**Where:** [Tumblr → Register an application](https://www.tumblr.com/oauth/apps).

**Review reality:** no formal app review. Tumblr applies rate limits per app
and can ask you to contact them for higher limits.
Docs: [Tumblr API v2](https://www.tumblr.com/docs/en/api/v2).

## WordPress

**What Zenister does:** publish articles with images (uploaded to the site's
media library, the first one as featured image) and inbox (comments on the
site's articles). Self-hosted WordPress 5.6 or later, through the REST API.

**Auth:** The person enters their site URL, username and an application
password created on their own site. No developer app and no fields in
`/admin`.

**Redirect URL:** none.

**Where:** In WordPress, Users → Profile → Application Passwords. The site's
REST API must be reachable from your Zenister server; some security plugins or
hosts block it or strip the `Authorization` header.
Docs: [Application Passwords](https://make.wordpress.org/core/2020/11/05/application-passwords-integration-guide/).

**Review reality:** none.

---

## Easiest to start with

Bluesky, Mastodon, Telegram and WordPress need no platform review. Bluesky,
Mastodon and WordPress need no developer app at all, and Telegram only needs a
bot token from @BotFather. Switch those on first, then work through the
platforms that need review one at a time, starting with publish only.

If you would rather not run the review process yourself, [Zenister
Cloud](https://zenister.ai) uses apps that have already been through review on
each platform.
