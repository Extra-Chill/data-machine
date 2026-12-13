# Instagram handles

Venues expose `instagram` through venue reads (`get-venue`, `Venue_Taxonomy::get_venue_data`, profile reads). Stored at `_venue_instagram`, it is editable through `VenueProfileMutations::updateProfile` with the usual expected revision, or `update-venue`. Artist terms store the same field at `instagram`; `events-by-term` and filter hierarchy term data expose it. Missing handles read as empty strings.

Both accept usernames, leading `@`, and Instagram profile URLs (with optional www, scheme and trailing slash). Values are lowercased and restricted to 1–30 ASCII letters, digits, periods and underscores. Empty strings clear handles. Invalid values return `instagram_invalid` without changing stored data.

## Set streaming and social links

`data-machine-events/set-term-links` is available through the WordPress Abilities API and REST to users with the Events write capability (`edit_others_posts` by default). Pass `taxonomy` (`artist` or `venue`), a positive local `term_id`, and a non-empty `links` object:

```sh
wp data-machine-events set-term-links artist 123 --links='{"spotify":"open.spotify.com/artist/example","instagram":"@Artist.Name"}'
wp data-machine-events set-term-links artist 123 --links='{"spotify":""}'
```

Omitted keys are unchanged. Use `""` to clear a key. If any key or value is invalid, nothing is written. The default URL keys are `website`, `spotify`, `apple_music`, `bandcamp`, `soundcloud`, `youtube`, `tiktok`, `facebook`, and `x`. Missing schemes default to HTTPS; platform URLs are upgraded to HTTPS and checked against their platform hosts. `website` accepts public HTTP or HTTPS hosts. The `datamachine_events_term_link_platforms` filter accepts platform-to-host-list entries (including `*.example.com` subdomain patterns) or `true` for any public host.

The ability returns `term_id`, `taxonomy`, `instagram`, and a `links` URL object. `events-by-term` and filter term data expose `instagram` and `links` for artists and venues. Instagram uses the existing handle field, not the URL object. The venue website continues to use the canonical venue profile field and appears in `links` when valid.

## Instagram-only backfill

The write-authorized `data-machine-events/set-term-instagram` ability accepts `taxonomy` (`venue` or `artist`), positive `term_id`, and `instagram`. Its thin CLI adapter is:

```sh
wp data-machine-events set-term-instagram venue 1531 '@MusicFarm'
wp data-machine-events set-term-instagram artist 123 'https://www.instagram.com/Artist.Name/'
wp data-machine-events set-term-instagram artist 123 ''
```

Invoke once per known term to backfill. No handles are guessed or scraped. Venue writes use the canonical mutation lock, transaction, and revision contract; artist writes validate the local taxonomy and persist term meta. Consumers can pass these handles to roundup tag placement / Instagram carousel user_tags without a leading `@`.
