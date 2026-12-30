# Fill a Word document template

Upload a macro-free `.docx` to the Media Library. The caller (or the acting agent's owner) must be able to read the attachment. The ability does not send email or change the template.

- Put `{{client}}` in a paragraph, table cell, header, footer, or note. A field may span adjacent text runs in a paragraph; the inserted text inherits the first run's formatting.
- Put `{{#include_terms}}` and `{{/include_terms}}` alone in separate sibling paragraphs around optional content. Supply `true` to keep the content or `false` to remove it. The marker paragraphs are removed either way.
- Put `{{#services}}` at the start of a template row's first cell and `{{/services}}` at the end of its last cell. Fields inside the row, such as `{{description}}` and `{{fee}}`, come from each item in `services`. An empty list removes the template row.

Example input to `datamachine/fill-document`:

```json
{
  "attachment_id": 42,
  "filename": "proposal.docx",
  "values": {
    "client": "River & Co.",
    "include_terms": true,
    "services": [{ "description": "Advisory", "fee": "$250" }]
  }
}
```

Field names use letters, numbers, hyphens and underscores. Any other double braces in the template are an error, so a mistyped field can't reach the reader. Text fields take strings or numbers, inserted as plain text; line breaks and tabs are kept. Supply every declared field, including fields in optional content, and no extras. If you don't know the fields, pass an empty `values` object: the error describes the expected names and types when fields are required.

Use the returned `path` in the `attachments` array of `datamachine/email-save-draft`. The ability also returns `template_sha256` and the supplied `values`. Output requires a filesystem-backed Data Machine private root, and expires under the existing file retention policy. PHP DOM and ZipArchive are required. Templates are limited to 16 MiB compressed, 32 MiB expanded, 1,024 ZIP entries and 4 MiB per XML part.
