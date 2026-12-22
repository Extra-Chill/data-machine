# Instagram Login

Use Instagram API with Instagram Login (Business Login for Instagram) to connect a professional account without a Facebook Page. In **Data Machine → Settings → Auth Providers → Instagram**, choose **Instagram Login** as the method for new connections and enter the **Instagram App ID** and **Instagram App Secret** shown under the Meta app's Instagram product. These are not the Facebook App ID and secret. Save, then connect. For Facebook Login, choose **Facebook Login** and continue to use the Facebook credentials and linked Page.

The preference affects only new OAuth flows. An existing connection keeps its saved method; a record without a method uses Facebook Login and its existing Page token without migration. Reconnecting replaces the current account. There is no multi-account storage in this release.

Register these URLs on the WordPress site's public HTTPS origin (include the WordPress subdirectory if applicable):

| Meta setting | Path |
| --- | --- |
| OAuth redirect | `/datamachine-auth/instagram/` |
| Deauthorize callback | `/datamachine-auth/instagram/?instagram_action=deauthorize` |
| Data deletion callback | `/datamachine-auth/instagram/?instagram_action=delete_data` |

The [Business Login flow][login] exchanges the code for an Instagram token and extends it to a 60-day token. Data Machine schedules a proactive refresh through WP-Cron; keep cron running. After connecting, the app attempts to subscribe to `comments,messages` on the Instagram account. Failure does not block the connection: `wp datamachine-socials instagram status` shows the outcome **at connect**, not a live check. Configure the app's Webhooks product and a webhook receiver separately. Facebook Page subscription behavior is unchanged (#4389 and #4391 track separate Facebook subscription work).

The privacy callbacks verify Meta's `signed_request` with the Instagram app secret. They remove the matching Instagram Login connection, never an unrelated account or a Facebook Login connection. The [data deletion callback][deletion] returns `url` and `confirmation_code`; the anonymous status URL reports completion for 30 days without exposing the account identity. This removes the stored connection and its credentials, not posts on Instagram or independent WordPress posts. It does not provide broader erasure of campaign records.

## v23.0 endpoint compatibility

Paths are relative to the chosen Graph API origin (`graph.instagram.com/v23.0` for Instagram Login, `graph.facebook.com/v23.0` for Facebook Login). Instagram Login uses the professional account's user token throughout. Facebook Login uses the Page token when present, the Instagram identity for media, and the Page ID for messaging. The table describes Meta's documented API contract, not a live app-review result.

| Operation | Endpoint | Instagram Login |
| --- | --- | --- |
| List own media, including keyword-DM media discovery | `GET /{ig-user-id}/media` | **Works**. [IG User Media][user-media] |
| Read media, children, metadata or permalink | `GET /{media-id}` (including `children` field expansion) | **Works**. [IG Media][media] |
| Read one or all pages of comments | `GET /{media-id}/comments`; timestamp lookup `GET /{comment-id}` | **Works** for owned media. [Comment moderation][comments] |
| Reply publicly | `POST /{comment-id}/replies` | **Works**. [Comment moderation][comments] |
| Hide/unhide or delete a comment | `POST /{comment-id}` with `hide=true/false`; `DELETE /{comment-id}` | **Works** via Meta; no standalone hide/delete-comment ability in this plugin. [Comment moderation][comments] |
| Send a private reply to a comment | `POST /{messaging-node}/messages` with `recipient: {comment_id}` | **Works with differences**: messaging node is the IG user ID rather than Page ID. [Private Replies][private-replies] |
| Send a DM | `POST /{messaging-node}/messages` with `recipient: {id}` | **Works with differences**: IG user ID in path, Instagram-scoped recipient ID, no Facebook `messaging_type` field. [Send API][send] |
| Read conversations and messages | `GET /{messaging-node}/conversations?platform=instagram`; `GET /{conversation-id}?fields=messages{…}` | **Works with differences**: list under the IG user ID and use the returned conversation ID. Meta limits requests-folder visibility. [Conversations API][conversations] |
| Publish single image or carousel (up to 20 items), reel or story | `POST /{ig-user-id}/media`, `GET /{container-id}?fields=status_code`, `POST /{ig-user-id}/media_publish`, `GET /{media-id}?fields=id,permalink` | **Works with differences**: Stories are business-account only. `user_tags` and `collaborators` are container parameters for supported media types, not Story changes; tags go on individual carousel items. [Content Publishing][publish], [IG User Media][user-media] |
| Media insights | `GET /{media-id}` and `GET /{media-id}/insights` | **Works with differences**: available metrics depend on the media type, account and API version. [Insights][insights] |
| Account insights | `GET /{ig-user-id}` and `GET /{ig-user-id}/insights` | **Works with differences**: metric availability and breakdowns depend on account eligibility, period and API version. [Insights][insights] |
| Edit caption, archive or delete published media | Legacy attempts: `POST /{media-id}` or `DELETE /{media-id}` | **Unavailable** under Instagram Login. Use the Instagram app. Media deletion is distinct from comment deletion. [IG Media][media], #4381 |
| Keyword-DM polling | `GET /{ig-user-id}/media`, `GET /{media-id}/comments`, then private reply (and optional public reply) | **Works with differences**: uses the same auth-aware messaging node and comment window as direct private replies. [Comments][comments], [Private Replies][private-replies] |
| Business Discovery | `GET /{ig-user-id}?fields=business_discovery.username(…)` | **Unavailable**. Account fetch and post-image lookup require Facebook Login and return `instagram_business_discovery_unavailable`. [Business Discovery][discovery] |
| Hashtag search | `GET /ig_hashtag_search`, `GET /{hashtag-id}/recent_media` or `/top_media` | **Unavailable**. Requires Facebook Login; no hashtag-search ability in this plugin. [Hashtag Search][hashtags] |
| Subscribe app | `POST /{ig-user-id}/subscribed_apps?subscribed_fields=comments,messages` | **Works with differences**: subscribes the IG account, not a Facebook Page. [Webhooks][webhooks] |

## Campaign limits

- [Private replies][private-replies]: one per comment within **7 days** of the comment; Live comments can only be replied to while the broadcast is live. A private reply alone does not open the follow-up messaging window.
- [Messaging][send]: automated follow-up is only allowed within the **24-hour** window after a user messages the account. The [`HUMAN_AGENT` tag][human-agent] allows approved **human** follow-up for up to **7 days**, not automated campaigns. The plugin does not send that tag.
- Plan for the **200 automated DMs/hour** limit and [Graph API rate limits][limits]. Meta's limits also vary by endpoint and use case; treat throttles as backpressure, not permission to retry indefinitely.
- [Content publishing][publish] cannot attach Instagram's licensed music. Set captions, collaborator invites and user tags at publish time where supported. Caption edits are not supported (#4381).

[login]: https://developers.facebook.com/docs/instagram-platform/instagram-api-with-instagram-login/business-login/
[deletion]: https://developers.facebook.com/docs/development/create-an-app/app-dashboard/data-deletion-callback/
[user-media]: https://developers.facebook.com/docs/instagram-platform/instagram-graph-api/reference/ig-user/media/
[media]: https://developers.facebook.com/docs/instagram-platform/instagram-graph-api/reference/ig-media/
[comments]: https://developers.facebook.com/docs/instagram-platform/instagram-api-with-instagram-login/comment-moderation/
[private-replies]: https://developers.facebook.com/docs/instagram-platform/instagram-api-with-instagram-login/private-replies/
[send]: https://developers.facebook.com/docs/instagram-platform/instagram-api-with-instagram-login/messaging-api/
[conversations]: https://developers.facebook.com/docs/instagram-platform/instagram-api-with-instagram-login/conversations-api/
[publish]: https://developers.facebook.com/docs/instagram-platform/instagram-api-with-instagram-login/content-publishing/
[insights]: https://developers.facebook.com/docs/instagram-platform/instagram-api-with-instagram-login/insights/
[discovery]: https://developers.facebook.com/docs/instagram-platform/instagram-api-with-facebook-login/business-discovery/
[hashtags]: https://developers.facebook.com/docs/instagram-platform/instagram-api-with-facebook-login/hashtag-search/
[webhooks]: https://developers.facebook.com/docs/instagram-platform/webhooks/
[human-agent]: https://developers.facebook.com/docs/messenger-platform/send-messages/message-tags/#human_agent
[limits]: https://developers.facebook.com/docs/graph-api/overview/rate-limiting/
