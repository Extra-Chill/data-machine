# Video rendering

`datamachine/render-video` queues an edit and returns `{job_id, status}`. The Action Scheduler worker resolves and validates the sources, renders the MP4, and imports it into the Media Library. Poll `datamachine/render-video-status` with `{ "job_id": 42 }` for the job state. On completion the response also includes `attachment_id`, `url`, `duration_ms`, `width`, and `height`; on failure it includes `error`. Both abilities require Data Machine management access.

```json
{
  "title": "Interview edit",
  "segments": [
    { "source": 17, "kind": "video", "in_ms": 1200, "out_ms": 8600 },
    { "source": 21, "kind": "image", "duration_ms": 1500, "motion": "zoom_in" }
  ],
  "captions": [
    { "text": "Introduction", "start_ms": 0, "end_ms": 2200, "position": "bottom" }
  ],
  "output": { "fit": "source" }
}
```

- Segment `source` accepts a local Media Library attachment ID or a public HTTP(S) URL. The edit may include up to 20 segments and 90 seconds of selected media. Videos default to the start or end of the source when a trim endpoint is omitted. Stills require `duration_ms`.
- The default output is a 1080×1920 cover crop at 30 fps. `fit: source` uses the first segment's display dimensions, padding odd edges for H.264 and fitting other segments inside that canvas without cropping to fill. Explicit motion can still zoom into the frame.
- Source audio is preserved, with silence for stills and silent clips. An `audio` attachment ID replaces the source audio with a trimmed, faded bed. `transition` defaults to `cut`; `crossfade` overlaps adjacent segments by up to 500 ms. Caption times are relative to the finished edit. Caption styles accept `font_size`, `color`, and `background` (colors are `#RRGGBB`).

Install `ffmpeg` and `ffprobe` on the PHP worker's PATH. The ffmpeg build needs H.264 and AAC encoders and libass for captions. PHP must allow `exec` and `proc_open`.

For WP-CLI, omit `--wait` to print the queued job ID, or use `--wait` to run or wait for that job's scheduled action and print the completed result:

```sh
wp datamachine media render-video --spec=edit.json --wait
```
