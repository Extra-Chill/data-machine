# Instagram Handler

Social media integration for Instagram with support for images, carousels, Reels (video), Stories, comments, and account management.

## Architecture

**Base Class**: Extends PublishHandler (@since v0.2.0)

**Inherited Functionality**:
- Engine data retrieval via `getSourceUrl()` and `getImageFilePath()`
- Image validation via `validateImage()`
- Standardized responses via `successResponse()` and `errorResponse()`

**Publish Handler**: `instagram_publish` — registered via `HandlerRegistrationTrait`

**Abilities** (6 registered):
- `datamachine/instagram-publish` — publish images, carousels, Reels, Stories
- `datamachine/instagram-account` — get authenticated account info
- `datamachine/instagram-read` — list posts, get details, get comments
- `datamachine/instagram-update` — enable or disable comments, or delete media
- `datamachine/instagram-delete` — dedicated delete primitive
- `datamachine/instagram-comment-reply` — reply to comments

## Authentication

### OAuth 2.0 Configuration

**Provider**: `InstagramAuth` (extends `BaseOAuth2Provider`)

**Required Scopes**:
- `instagram_business_basic`
- `instagram_business_content_publish`
- `instagram_business_manage_messages`
- `instagram_business_manage_comments`

**Token Lifecycle**:
- Initial auth returns a short-lived token
- Automatically exchanged for a long-lived token (60 days)
- Proactive refresh scheduled via `schedule_proactive_refresh()`
- Cron event: `datamachine_refresh_token_instagram`
- Refresh uses `ig_refresh_token` grant type

**OAuth URLs**: `/datamachine-auth/instagram/`

## Publishing

### Media Kinds

Instagram supports four distinct publishing modes via the `media_kind` parameter:

| Media Kind | API Type | Required Input | Notes |
|------------|----------|----------------|-------|
| `image` | `IMAGE` | `image_urls` (1) | Default. Single image post. |
| `carousel` | `CAROUSEL` | `image_urls` (2-10) | Auto-detected from image count. |
| `reel` | `REELS` | `video_url` | Video Reel. Longer processing time. |
| `story` | `STORIES` | `story_image_url` or `video_url` | Ephemeral (24h). No captions via API. |

### Container Flow

All publishing follows the Instagram Graph API container pattern:

```
1. POST graph.instagram.com/{user_id}/media
   → Create container (returns container_id)

2. GET graph.instagram.com/{container_id}?fields=status_code
   → Poll until FINISHED (retry with backoff)

3. POST graph.instagram.com/{user_id}/media_publish
   → Publish container (returns media_id)

4. GET graph.instagram.com/{media_id}?fields=id,permalink
   → Fetch permalink
```

### Processing Timeouts

| Media Type | Max Retries | Poll Interval | Max Wait |
|------------|-------------|---------------|----------|
| Image | 10 | 1s | ~10s |
| Carousel (per item) | 10 | 1s | ~10s |
| Reel (video) | 30 | 2s | ~60s |
| Story (image) | 10 | 1s | ~10s |
| Story (video) | 30 | 2s | ~60s |

### Publish Input Schema

```php
[
    'content'         => 'Caption text (max 2200 chars)',  // Required
    'media_kind'      => 'image',                          // image|carousel|reel|story
    'image_urls'      => ['https://...'],                  // For image/carousel
    'video_url'       => 'https://...',                    // For reel/story
    'story_image_url' => 'https://...',                    // For story (image)
    'cover_url'       => 'https://...',                    // For reel (optional)
    'share_to_feed'   => true,                             // For reel (default true)
    'aspect_ratio'    => '4:5',                            // For image (1:1|4:5|3:4|1.91:1)
    'source_url'      => 'https://...',                    // Appended to caption
    'post_id'         => 42,                               // Optional source WP post
    'keyword_dm'      => [                                 // Optional comment-keyword DM opt-in
        'enabled'         => true,
        'keywords'        => 'GUIDE',                      // string or array; required unless site default keywords are set
        'template'        => 'Here you go: {url}',         // required unless a site default template is set
        'destination_url' => 'https://...',                // falls back to post_id permalink, then source_url
    ],
]
```

### Per-photo user tags

`datamachine/instagram-publish` accepts `user_tags` for a single image as before.
For a carousel (explicit `media_kind: carousel` or auto-detected from multiple
`image_urls`), use `carousel_user_tags`: an array of tag arrays aligned exactly
to `image_urls`. Include `[]` for every untagged slide; do not omit entries or
combine this field with nonempty `user_tags`.

```json
{
  "content": "This week's shows",
  "image_urls": ["https://example.com/1.jpg", "https://example.com/2.jpg"],
  "carousel_user_tags": [
    [{"username": "venue_account", "x": 0.25, "y": 0.75},
     {"username": "artist_account", "x": 0.75, "y": 0.75}],
    []
  ]
}
```

Each photo permits up to **20 tags**, independently of other slides. Every tag
requires a username and numeric `x`/`y` coordinates in `[0, 1]`. Tags are sent as
`user_tags` on the corresponding child container (`is_carousel_item=true`),
never on the carousel parent. Reels and Stories do not accept these fields.

Invalid input is rejected before authentication or container creation. If Graph
rejects a child, publishing stops without dropping tags or publishing the
carousel. The error includes the **1-based slide number**, submitted usernames,
and the API error when available; error data also contains `slide` and
`usernames`. Graph does not always identify which username failed, so the
submitted list is context, not a claim that every listed account is invalid.
Callers can validate those accounts, correct the input, and retry. Containers
created earlier in a failed attempt remain unpublished.

### Publish Output

```php
[
    'success'    => true,
    'media_id'   => '17891234567890',
    'media_kind' => 'reel',
    'permalink'  => 'https://www.instagram.com/reel/ABC123/',
]
```

## Configuration Options

### Handler Settings

**Default Aspect Ratio** (`default_aspect_ratio`):
- Options: `1:1`, `4:5` (default), `3:4`, `1.91:1`

**Caption Source** (`caption_source`):
- `content` (default) — use post content
- `post_excerpt` — use post excerpt
- `post_title` — use post title

### Platform Constraints

- **Character limit**: 2200
- **Max images**: 10 (carousel)
- **Supported aspect ratios**: 1:1, 4:5, 3:4, 1.91:1
- **Text-only posts**: Not supported (Instagram API requires media)

## REST API Endpoints

### Publishing

| Endpoint | Method | Description |
|----------|--------|-------------|
| `/datamachine/v1/socials/post` | POST | Cross-platform post (supports media_kind) |
| `/datamachine/v1/socials/instagram/reel` | POST | Dedicated Reel publish |
| `/datamachine/v1/socials/instagram/story` | POST | Dedicated Story publish |

### Reading

| Endpoint | Method | Description |
|----------|--------|-------------|
| `/datamachine/v1/socials/instagram/media` | GET | List posts, get details, get comments |

### Updating

| Endpoint | Method | Description |
|----------|--------|-------------|
| `/datamachine/v1/socials/instagram/update` | POST | Enable or disable comments, or delete media |
| `/datamachine/v1/socials/instagram/comments/reply` | POST | Reply to a comment |

The update endpoint and `datamachine/instagram-update` both take `action` and `media_id`.
For `action: comments`, include `comment_enabled` as a boolean (`true` or `false`).
For `action: delete`, only the media ID is needed. The plugin sends a `DELETE` request to `graph.facebook.com`.

### Platform Info

| Endpoint | Method | Description |
|----------|--------|-------------|
| `/datamachine/v1/socials/platforms` | GET | Instagram config (limits, supported features) |
| `/datamachine/v1/socials/auth/status` | GET | Auth status for all platforms |

## CLI Commands

All commands under `wp datamachine-socials instagram`:

### Publishing

```bash
# Single image post
wp datamachine-socials instagram publish "Caption" --image=https://example.com/photo.jpg

# Carousel (multiple --image flags)
wp datamachine-socials instagram publish "Multi" --image=https://a.jpg --image=https://b.jpg

# Reel
wp datamachine-socials instagram publish-reel "Caption" --video=https://example.com/clip.mp4
wp datamachine-socials instagram publish-reel "Caption" --video=URL --cover=URL --no-feed

# Story
wp datamachine-socials instagram publish-story --image=https://example.com/story.jpg
wp datamachine-socials instagram publish-story --video=https://example.com/story.mp4
```

### Reading

```bash
# List recent posts
wp datamachine-socials instagram posts [--limit=25] [--after=cursor] [--format=table|json]

# Get post details
wp datamachine-socials instagram post <media_id> [--format=table|json]

# Get comments on a post
wp datamachine-socials instagram comments <media_id> [--limit=25] [--format=table|json]
```

### Updating

```bash
# Enable or disable commenting (pass exactly one flag)
wp datamachine-socials instagram comments <media_id> --enable
wp datamachine-socials instagram comments <media_id> --disable

# Delete
wp datamachine-socials instagram delete <media_id>

# Reply to comment
wp datamachine-socials instagram reply-comment <comment_id> "Reply text"
```

### Account

```bash
# Auth status, token expiry, cron schedule
wp datamachine-socials instagram status
```

## Abilities

| Ability | Description |
|---------|-------------|
| `datamachine/instagram-read` | List posts, get details, get comments, read DM conversations |
| `datamachine/instagram-update` | Toggle comments (`comments`) or delete media (`delete`) |
| `datamachine/instagram-delete` | Delete media |
| `datamachine/instagram-comment-reply` | Reply to a comment |
| `datamachine/instagram-publish` | Publish image, carousel, Reel (`media_kind=reel`), or Story (`media_kind=story`) |
| `datamachine/instagram-message-send` | Send a direct message |

## Error Handling

### Authentication Errors

- **Provider not available**: Instagram auth not configured
- **Not authenticated**: OAuth not connected
- **Token unavailable**: Token expired and refresh failed

### API Errors

- **Container creation failure**: Invalid media URL, unsupported format, or permissions issue
- **Processing timeout**: Video too large or server-side processing failure
- **Publish failure**: Container not ready or quota exceeded
- **Delete failure**: Check the media type and whether the access token has `instagram_manage_contents`. The default OAuth scopes do not request it yet, so the Meta app needs that permission before deletion can work.

### Validation Errors

- **No media**: Instagram requires at least one image for feed posts
- **Invalid URLs**: Image/video URLs validated before API calls
- **Character limit**: Captions truncated to 2200 characters with ellipsis
- **Carousel limit**: Maximum 10 images per carousel

## Instagram API Limitations

- **No text-only posts**: Every feed post requires at least one image
- **Stories have no captions**: The API does not support caption text on Stories
- **No caption edits, archiving, or new collaborators after publishing**: The Graph API cannot make these changes. If you need to replace a post through the API, the only option is to delete it and republish.
- **Comment settings**: Live video is not supported.
- **Deletion**: Requires `instagram_manage_contents` and supports non-ad posts, Stories, Reels, and whole carousel albums. Individual carousel children cannot be deleted.
- **Reel cover images**: Optional but recommended for better thumbnail control
- **Token refresh**: Long-lived tokens expire after 60 days — proactive refresh handles this automatically

## Comment-keyword DMs

Send a private reply with the post link when someone comments a configured keyword (a word or an emoji). This is opt-in per post: turn it on at publish time with the `keyword_dm` option, or on a live post with `wp datamachine-socials instagram keyword-dm enable --media-id=<id> --url=<link> --keyword=GUIDE --template="Here is the guide: {url}"`. There is no built-in keyword or template: pass them when enabling, or set site defaults first with `wp datamachine-socials instagram keyword-dm settings --keyword=GUIDE --template="Here is the guide: {url}"`. See [Instagram comment-keyword DMs](instagram-keyword-dm.md) for abilities, settings, required permissions and webhook wiring.
