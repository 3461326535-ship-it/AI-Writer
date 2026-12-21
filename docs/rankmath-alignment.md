# Rank Math on-page alignment

This is an editorial quality pass, not a synthetic score write. The plugin never stores a made-up `rank_math_seo_score`; it improves the actual fields/content read by Rank Math and measures them with Rank Math's own client-side analyzer bundle (1.0.283).

## What changes on newly generated articles

1. **SEO title and description**
   - SEO generation explicitly asks for the exact primary phrase at the start of the title and near the start of a 120–155 character description.
   - Deterministic normalization keeps the primary phrase verbatim, caps the title at 60 characters and description at 160, and repairs missing phrases without inventing facts.
   - Meta title is still stored in `rank_math_title`, description in `rank_math_description`, primary focus in the custom fields and `rank_math_focus_keyword`.
2. **Rank Math focus keywords**
   - `_lisun_focus_keyword` remains the single primary keyword.
   - `rank_math_focus_keyword` may contain the primary first plus up to three naturally occurring secondary terms for Rank Math Pro. The product model (for example `ZY-3`) is considered first; shorter forms of the primary phrase are only considered if density is still below the healthy band.
   - Density is estimated against full article text before adding a term. No term is inserted into the prose and any term already above the healthy upper bound is not added. Actual demo ZY-3 article: primary appeared naturally 6 times, product model 17 times; Rank Math measured 24 matches after TOC and density 1.15%, best score 6/6. No prose words were added for density.
3. **Permalink**
   - New Latin-keyword articles receive a concise slug from the primary keyword (`needle-flame-test-ignition-duration`) rather than WordPress's full headline-derived slug. WordPress still handles slug uniqueness and old-slug redirects.
   - The keyword slug is a genuine descriptive URL. Rank Math's optional URL-length test can still fail because the fixed domain/category prefix is already long; the keyword-in-URL test gains more than the length test loses.
4. **Image alt and supplementary figures**
   - Hero/supporting image alt text starts with the primary phrase and retains the actual attachment description; captions remain the selected attachment's caption/title.
   - The group media selection freezes up to two additional distinct, same-model images (curated folder only, preferring descriptive metadata, excluding the old fixed product image). They render as a small lazy-loaded gallery with their own captions. If those optional attachments disappear they are omitted; they never trigger legacy image fallback.
5. **Readability**
   - Writer prompt asks for short paragraphs, around 2–4 sentences and ≤90 words.
   - A deterministic post-pass splits only paragraphs over 105 words at sentence boundaries, leaving wording unchanged. It refuses a split if a single sentence still exceeds 120 words rather than cutting through a sentence/tag. In the live article max paragraph word count changed from 235 to 104.
6. **Table of contents**
   - Adds a real `wp-block-rank-math-toc-block` structure generated from the article's H2/H3 headings, with stable `lisun-ai-section-*` ids and working anchor links. The title uses a styled paragraph rather than a new H2, so the academic/DOM heading order stays intact. Scoped styles live in `assets/css/article.css`.

## Measured result on demo1 post 28196

Measured with Rank Math 1.0.283's `assets/admin/js/analyzer.js` plus the site's official WordPress `wordcount`, `autop`, and `url` packages. Inputs were exported from the saved post (Rank Math title/description/focus keywords, pretty URL, raw news body, featured thumbnail and alt). The same inputs were re-measured after saving the transformed article.

| Item | Before | After |
| --- | ---: | ---: |
| Overall on-page SEO score | 58 (60/104) | **81 (84/104)** |
| Keyword in title | 36/36 | 36/36 |
| Keyword in meta description | 0/2 | 2/2 |
| Keyword in permalink | 0/5 | 5/5 |
| Keyword in image alt | 0/2 | 2/2 |
| Keyword density | 0/6 (0.29%) | 6/6 (1.15%) |
| Paragraph length | 0/3 (235-word paragraph) | 3/3 (max 104 words) |
| Content assets | 2/6 | 6/6 |
| Internal links | 5/5 | 5/5 |
| Table of contents | 0/2 | 2/2 |

Remaining non-max tests intentionally not chased: external links (site policy forbids external links in generated articles), title sentiment/clickbait words, a number in an editorial title where no listicle applies, the paid Content AI test, longer content beyond the configured range, and full URL ≤75 characters which cannot include the 35-character keyword slug under this site's existing domain/category prefix. These ceilings mean the score is not forced to 100 and the title/prose are not degraded to chase points.

Existing published articles are not mass-rewritten. The already-published demo1 post 28196 was upgraded as the verification article; its old URL redirects to the concise URL. New group articles receive these changes automatically. Manual/non-group jobs and articles generated with SEO metadata disabled do not have this normalization pass.
