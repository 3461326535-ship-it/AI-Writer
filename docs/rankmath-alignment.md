# Rank Math on-page alignment

This is an editorial quality pass, not a synthetic score write. The plugin never stores a made-up `rank_math_seo_score`; it improves the actual fields/content read by Rank Math and measures them with Rank Math's own client-side analyzer bundle (1.0.283).

## What changes on newly generated articles

1. **SEO title and description**
   - SEO generation explicitly asks for the exact primary phrase at the start of the title and near the start of a 120–155 character description.
   - Deterministic normalization keeps the primary phrase verbatim, caps the title at 60 characters and description at 160, and repairs missing phrases without inventing facts.
   - For English articles with a real alphanumeric product model, the SEO title uses the factual pattern `Needle Flame Test Ignition Duration: A Clear ZY-3 Guide`. A title that already has both a real number and accurate positive wording is kept. This earns Rank Math's title-number and title-sentiment tests without clickbait, superlatives, invented figures or changing the article H1/title.
   - Meta title is still stored in `rank_math_title`, description in `rank_math_description`, primary focus in the custom fields and `rank_math_focus_keyword`.
2. **Rank Math focus keywords**
   - `_lisun_focus_keyword` remains the single primary keyword.
   - `rank_math_focus_keyword` may contain the primary first plus up to three naturally occurring secondary terms for Rank Math Pro. The product model (for example `ZY-3`) is considered first; shorter forms of the primary phrase are only considered if density is still below the healthy band.
   - Density is estimated against full article text before adding a term. No term is inserted into the prose and any term already above the healthy upper bound is not added. In the verification copy, the naturally frequent product model `ZY-3` was added as a secondary focus keyword; Rank Math measured 24 matches and 1.17% density, best score 6/6. No prose words were added for density.
3. **Permalink**
   - New Latin-keyword articles receive a concise slug from the primary keyword (`needle-flame-test-ignition-duration`) rather than WordPress's full headline-derived slug. WordPress still handles slug uniqueness and old-slug redirects.
   - The keyword slug is a genuine descriptive URL. Rank Math's optional URL-length test can still fail because the fixed domain/category prefix is already long; the keyword-in-URL test gains more than the length test loses.
4. **Image alt and supplementary figures**
   - Hero/supporting image alt text starts with the primary phrase and retains the actual attachment description; captions remain the selected attachment's caption/title.
   - The group media selection freezes up to two additional distinct, same-model images (curated folder only, preferring descriptive metadata, excluding the old fixed product image). They render as a small lazy-loaded gallery with their own captions. If those optional attachments disappear they are omitted; they never trigger legacy image fallback.
5. **Readability**
   - Writer prompt asks for short paragraphs, around 2–4 sentences and ≤90 words.
   - A deterministic post-pass splits only paragraphs over 105 words at sentence boundaries, leaving wording unchanged. It refuses a split if a single sentence still exceeds 120 words rather than cutting through a sentence/tag. In the verification copy, max paragraph word count changed from 235 to 104.
6. **Table of contents: leave it to the existing plugin**
   - The site already runs Easy Table of Contents, which owns the TOC, its anchors and styling. This alignment pass does not generate a TOC, assign heading ids, add TOC CSS or inject any second TOC markup.
7. **Chinese articles stay Chinese**
   - The Chinese writer prompt requires Chinese structural headings (摘要 / 引言 / 结论 / 参考文献) and forbids English explanatory boilerplate in Chinese prose or image captions; product models, standards and proper nouns may remain as-is.
   - A deterministic Chinese localization pass changes only leaked standard labels such as `Abstract`, `1. Introduction`, `Conclusion`, and `References`.
   - Mixed Chinese/Latin keywords keep only their real ASCII model/standard fragment in the slug (`GDJS-015B选型` → `gdjs-015b`). A pure-Chinese keyword can take the model fragment from the article title; if no ASCII fragment exists at all, the new article uses `article-{ID}` instead of a Chinese or percent-encoded slug.
   - Chinese hero/supporting image alt and visible captions use Chinese model labels (for example `GDJS-015B 设备图` / `GDJS-015B 设备细节图 1`) rather than English attachment title/excerpt metadata. Keyword-stuffed comma-list captions are rejected globally at selection/rendering.
   - Verification article 28198 was repaired in place: slug `gdjs-015b`, headings 摘要 / 1. 引言 / … / 结论, Chinese alt/captions, no custom TOC; the Chinese prose itself was not rewritten.

## Measured result of the new-output rules (verification copy based on 28196)

Measured with Rank Math 1.0.283's `assets/admin/js/analyzer.js` plus the site's official WordPress `wordcount`, `autop`, and `url` packages. The configuration matches the actual demo1 editor: Rank Math does **not** award its TOC test merely because Easy Table of Contents is installed (`hasTOCPlugin=false`, confirmed by the editor showing 58 for the restored original). Inputs were a verification copy of post 28196 with the new rules applied (normalized metadata, accurate model-based title, primary + natural model keyword, keyword slug, keyword-aware alts, two supplementary images and sentence-boundary paragraph splits). The live post is not this verification copy.

| Item | Before | After |
| --- | ---: | ---: |
| Overall on-page SEO score | 58 (60/104) | **81 (84/104)** |
| Keyword in title | 36/36 | 36/36 |
| Keyword in meta description | 0/2 | 2/2 |
| Keyword in permalink | 0/5 | 5/5 |
| Keyword in image alt | 0/2 | 2/2 |
| Keyword density | 0/6 (0.29%) | 6/6 (1.17%) |
| Paragraph length | 0/3 (235-word paragraph) | 3/3 (max 104 words) |
| Content assets | 2/6 | 6/6 |
| Internal links | 5/5 | 5/5 |
| Title has a real product-model number | 0/1 | 1/1 |
| Title has accurate positive wording | 0/1 | 1/1 |
| Table of contents | 0/2 | 0/2 (not generated by AI-Writer; existing plugin handles displayed TOC) |

Remaining non-max tests intentionally not chased: external links (site policy forbids external links in generated articles), the paid Content AI test, longer content beyond the configured range, URL longer than 75 characters (the keyword slug is more valuable), and the TOC test which does not recognize the site's existing TOC plugin. The title additions are limited to the real model and an accurate word such as `Clear`/`Reliable`/`Accurate`; no exaggerated claim or invented number is used. These ceilings keep the score below 100 on purpose.

Existing published articles are not changed by these rules or by deployment. The temporary live verification edits on demo1 post 28196 were rolled back: its original title, body, metadata, modified timestamp and long URL were restored from the pre-change backup. New group articles receive the changes automatically at creation. Manual/non-group jobs and articles generated with SEO metadata disabled do not have this normalization pass. The score above is for a rule-output verification copy, not a claim that an old published post was rescored in place.
