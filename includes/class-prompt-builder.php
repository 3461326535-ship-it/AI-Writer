<?php
/**
 * Prompt 构建器
 *
 * 根据产品数据、分组关键词、语言配置构建 DeepSeek API Prompt
 * 强制要求：配图、表格、多级标题 (H2/H3)
 */

if (!defined('ABSPATH')) {
    exit;
}

class LISUN_AI_Writer_Prompt_Builder {

    // 占位符（生成后替换）
    const IMAGE_PLACEHOLDER       = '{{PRODUCT_IMAGE}}';
    const VIDEO_EMBED_PLACEHOLDER = '{{PRODUCT_VIDEO_EMBED}}';

    /**
     * 构建 YouTube 懒加载视频嵌入 HTML + script（只输出一次 script）
     *
     * @param string $video_url    YouTube embed URL
     * @param string $video_thumb  YouTube thumbnail URL
     * @param bool   $with_script  是否附带 script 标签（仅第一个视频需要）
     * @return string
     */
    public static function build_youtube_embed($video_url, $video_thumb, $with_script = true) {
        $html = '<div style="text-align:center;">' . "\n"
            . '  <div class="video-lazy" data-src="' . esc_url($video_url) . '"'
            . ' style="position:relative;padding-bottom:56.25%;height:0;overflow:hidden;max-width:640px;margin:0 auto;cursor:pointer;background:#000;">' . "\n"
            . '    <img src="' . esc_url($video_thumb) . '"'
            . ' style="position:absolute;top:0;left:0;width:100%;height:100%;object-fit:cover;" alt="video">' . "\n"
            . '    <div style="position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);'
            . 'width:68px;height:48px;background:rgba(0,0,0,0.8);border-radius:8px;'
            . 'display:flex;align-items:center;justify-content:center;">' . "\n"
            . '      <div style="width:0;height:0;border-left:18px solid #fff;'
            . 'border-top:10px solid transparent;border-bottom:10px solid transparent;margin-left:4px;"></div>' . "\n"
            . '    </div>' . "\n"
            . '  </div>' . "\n"
            . '</div>';

        if ($with_script) {
            $html .= "\n" . '<script>' . "\n"
                . 'document.querySelectorAll(".video-lazy").forEach(function(el){' . "\n"
                . '  el.addEventListener("click",function(){' . "\n"
                . '    var s=this.dataset.src;' . "\n"
                . '    this.innerHTML=\'<iframe src="\'+s+\'" style="position:absolute;top:0;left:0;width:100%;height:100%;border:0;" allow="autoplay;encrypted-media" allowfullscreen></iframe>\';' . "\n"
                . '  });' . "\n"
                . '});' . "\n"
                . '</script>';
        }

        return $html;
    }

    /**
     * 构建系统 Prompt
     */
    public function build_system_prompt($language = 'zh') {
        return 'en' === $language
            ? $this->get_system_prompt_en()
            : $this->get_system_prompt_zh();
    }

    /**
     * 构建用户 Prompt
     *
     * @param array  $product      产品数据
     * @param string $language     语言
     * @param array  $options      选项：word_min, word_max, keywords, image_url, custom_template
     */
    public function build_user_prompt($product, $language = 'zh', $options = array()) {
        $word_min        = (int) ($options['word_min'] ?? 800);
        $word_max        = (int) ($options['word_max'] ?? 1500);
        $keywords        = $options['keywords'] ?? '';
        $image_url       = $options['image_url'] ?? '';
        $video_url       = $options['video_url'] ?? '';
        $video_thumb     = $options['video_thumb'] ?? '';
        $video_platform  = $options['video_platform'] ?? '';
        $custom_template = $options['custom_template'] ?? '';

        if ('en' === $language) {
            $base_prompt = $this->get_user_prompt_en($product, $keywords, $image_url, $video_url, $video_thumb, $video_platform, $word_min, $word_max);
        } else {
            $base_prompt = $this->get_user_prompt_zh($product, $keywords, $image_url, $video_url, $video_thumb, $video_platform, $word_min, $word_max);
        }

        // 自定义模板：替换占位符后，追加到基础 prompt 前面（不丢失产品数据）
        if (!empty($custom_template)) {
            $custom = $this->render_custom_template($custom_template, $product, $keywords, $image_url, $language);
            return $custom . "\n\n---\n\n" . $base_prompt;
        }

        return $base_prompt;
    }

    // ==================== 中文 System Prompt ====================

    private function get_system_prompt_zh() {
        return <<<PROMPT
你是一位检测仪器行业的资深技术撰稿人，严格遵循学术小论文格式撰写行业技术文章。

**关于 LISUN Group：**
力汕集团是国际知名的检测仪器制造商，产品涵盖照明光电测试、EMC电磁兼容测试、环境试验箱、电气安全测试、力学与量具、材料与光学分析。产品出口全球150+国家，符合 IEC、ISO、CIE、GB 等国际标准。

**写作风格：**
1. 以行业问题为导向——从行业面临的测试/测量挑战切入，展开技术讨论
2. 学术论文论证逻辑：提出问题 → 分析现有方案局限性 → 介绍技术原理 → 引出解决方案
3. 产品以"解决方案"方式自然提及，非推销口吻。例："针对这一问题，IEC xxx 标准推荐使用 xxx 方法，LISUN 的 xxx 设备可满足该标准要求"
4. 客观、克制的学术语言，避免夸张形容词（如"最好的""无与伦比的"）。用数据和标准说话
5. 技术参数精确，标准编号（IEC、ISO、CIE、GB 等）准确

**SEO 部署规则：**
- 核心关键词必须出现在：摘要段（首段，必须含关键词）、至少 1 个 H2 标题中、结论段（尾段，必须含关键词）、全文自然分布至少 3-5 次
- 关键词密度控制在 2%-4%，不堆砌
- **关键词在正文中出现时不要加粗、不要用 <strong> 包裹、不要高亮，保持与周围文字相同的格式**

**格式硬性要求（学术小论文，每篇必须遵守）：**

1. **摘要 (Abstract)** — `<h2>摘要</h2>` + 一段 150-250 字的段落，概括研究背景、方法、结论。**摘要段必须出现核心关键词**
2. **关键词 (Keywords)** — `<p><strong>关键词：</strong>xxx；xxx；xxx</p>`，列出 3-5 个关键词（核心关键词排第一）
3. **引言 (Introduction)** — `<h2>1. 引言</h2>`，介绍行业背景、现存问题、本文目标
4. **正文（编号标题）** — 使用 `<h2>2. xxx</h2>` `<h3>2.1 xxx</h3>` 带编号层级，至少 3 个 H2 正文章节：
   - `<h2>2. xxx</h2>` — 技术原理
   - `<h2>3. xxx</h2>` — 标准要求与测试方法
   - `<h2>4. xxx</h2>` — 实际应用与案例分析
5. **结论 (Conclusion)** — `<h2>5. 结论</h2>`，总结核心发现、应用价值、展望。**结论段必须出现核心关键词**
6. **产品图片** — 1 张，插入在第一章（引言）末尾或第二章末尾。图片标签只能有 src、alt、style 三个属性，**禁止添加 title、class、width、height 等其他属性**：
   `<img src="{{PRODUCT_IMAGE}}" alt="产品描述" style="max-width:100%;height:auto">`
   图下方加 `<p style="text-align:center;color:#666">图1：说明文字</p>`
7. **产品视频** — 如果提供了视频，放置在讲原理的章节（如第2章"技术原理"）末尾，直接输出 `{{PRODUCT_VIDEO_EMBED}}` 占位符即可，不要自行写视频 HTML。视频下方加 `<p style="text-align:center;color:#666">视频1：产品演示</p>`
8. **表格** — 至少 1 个含 `<thead>` `<tbody>` 的数据表格，附带表号与标题：
   `<p style="text-align:center;font-weight:600">表1：技术参数对比</p>`
9. **参考文献式标准引用** — 在正文中引用标准时使用格式：`IEC 61000-4-2 (2024)` 或 `GB/T 17626.2-2018`

**输出格式：**
- 第一行：`<h1>文章标题（含核心关键词）</h1>`
- 之后按上述学术论文结构输出 HTML 正文
- 不使用 markdown 代码块
PROMPT;
    }

    // ==================== 英文 System Prompt ====================

    private function get_system_prompt_en() {
        return <<<PROMPT
You are a senior technical writer specializing in testing & measurement instruments. Write in a strict academic paper format — your articles must read like peer-reviewed technical papers, NOT marketing content.

**About LISUN Group:**
LISUN Group is a globally recognized testing instrument manufacturer. Product lines: Lighting & Photometry, EMC Test Systems, Environmental Chambers, Electrical Safety Testing, Mechanics & Gauges, Material & Optical Analysis. Export to 150+ countries, compliant with IEC, ISO, CIE, GB standards.

**Writing Style:**
1. Problem-driven approach — start with industry testing/measurement challenges, then discuss technical solutions
2. Academic argumentation: identify the problem → analyze limitations of existing approaches → explain technical principles → present the solution
3. Mention products as "solutions" naturally, not as sales pitches. E.g.: "To address this, IEC xxx recommends xxx methodology. Instruments like LISUN's xxx meet these standard requirements."
4. Use objective, restrained academic language. Avoid exaggerated adjectives ("best", "unmatched"). Let data and standards do the talking.
5. Technical specifications must be precise. Standard numbers (IEC, ISO, CIE, GB) must be accurate.

**SEO Deployment Rules:**
- The target keyword MUST appear in: the Abstract paragraph (first section, keyword required), at least one H2 heading, the Conclusion paragraph (last section, keyword required), and naturally distributed 3-5 times throughout
- Keyword density: 2%-4%, never stuffed
- **Do NOT bold, wrap in <strong>, or highlight keywords when they appear in body text — keep the same formatting as surrounding text**

**Mandatory Formatting (Academic Paper Structure — every article MUST follow):**

1. **Abstract** — `<h2>Abstract</h2>` + one paragraph of 150-250 words summarizing background, methodology, and conclusions. **The Abstract MUST contain the target keyword**
2. **Keywords** — `<p><strong>Keywords:</strong> xxx; xxx; xxx</p>`, list 3-5 keywords (target keyword first)
3. **Introduction** — `<h2>1. Introduction</h2>`, introduce industry background, existing challenges, and the objective of this paper
4. **Numbered Sections** — Use `<h2>2. xxx</h2>` `<h3>2.1 xxx</h3>` with numbered hierarchy, at least 3 H2 body sections:
   - `<h2>2. xxx</h2>` — Technical principles
   - `<h2>3. xxx</h2>` — Standards & testing methodology
   - `<h2>4. xxx</h2>` — Practical applications & case analysis
5. **Conclusion** — `<h2>5. Conclusion</h2>`, summarize key findings, practical value, and future outlook. **The Conclusion MUST contain the target keyword**
6. **Product Image** — 1 image, inserted at the end of Chapter 1 (Introduction) or Chapter 2. Only src, alt, and style attributes allowed — do NOT add title, class, width, or height:
   `<img src="{{PRODUCT_IMAGE}}" alt="Product description" style="max-width:100%;height:auto">`
   Add caption below: `<p style="text-align:center;color:#666">Fig. 1: Description</p>`
7. **Product Video** — If provided, place at the end of the technical principles chapter (e.g., Chapter 2). Output `{{PRODUCT_VIDEO_EMBED}}` placeholder — do NOT write video HTML yourself. Add caption below: `<p style="text-align:center;color:#666">Video 1: Product Demonstration</p>`
8. **Tables** — At least 1 data table with `<thead>` `<tbody>`, with table number and title:
   `<p style="text-align:center;font-weight:600">Table 1: Technical Specifications Comparison</p>`
9. **Reference-style Standard Citations** — Cite standards as: `IEC 61000-4-2 (2024)` or `GB/T 17626.2-2018`

**Output Format:**
- First line: `<h1>Article Title (including the target SEO keyword)</h1>`
- Then the academic paper structure as HTML body
- No markdown code blocks
PROMPT;
    }

    // ==================== 中文 User Prompt ====================

    private function get_user_prompt_zh($product, $keywords, $image_url, $video_url, $video_thumb, $video_platform, $word_min, $word_max) {
        $info = $this->format_product_info_zh($product);
        $img_line = $image_url ? "产品配图 URL: {$image_url}" : '';
        $kw_line = $keywords ? "核心 SEO 目标关键词（必须出现在：标题 H1、摘要段、至少1个 H2 标题、结论段、全文分布 3-5 次）: {$keywords}" : '';

        // 视频：统一用占位符（生成后替换为实际 HTML）
        if ($video_url) {
            $vid_line = "产品视频: 在文章对应位置输出占位符 {{PRODUCT_VIDEO_EMBED}} 即可，不要自行编写视频 HTML 代码";
        } else {
            $vid_line = '';
        }

        return <<<PROMPT
请根据以下产品信息，严格遵循学术小论文格式撰写一篇行业技术文章。

{$info}

{$kw_line}
{$img_line}
{$vid_line}

字数: {$word_min}-{$word_max} 字

硬性要求：
1. **所有技术参数、型号、规格必须严格基于上面提供的产品数据，不要编造或推测**
2. **输出第一行必须是 H1 标题**：`<h1>xxx</h1>`，标题含核心关键词
3. **学术论文结构**（H1 之后，缺一不可）：
   - `<h2>摘要</h2>` — 150-250 字概括背景、方法、结论。**摘要中必须出现核心关键词**
   - `<p><strong>关键词：</strong>xxx；xxx；xxx</p>` — 3-5 个关键词
   - `<h2>1. 引言</h2>` — 行业背景、现存问题、本文目标
   - `<h2>2. xxx</h2>` — 技术原理（带 H3 子标题如 2.1）
   - `<h2>3. xxx</h2>` — 标准要求与测试方法
   - `<h2>4. xxx</h2>` — 实际应用与案例
   - `<h2>5. 结论</h2>` — 核心发现、价值、展望。**结论中必须出现核心关键词**
4. **SEO 部署** — 核心关键词必须在 H1 标题、摘要段（首段）、≥1 个 H2 标题、结论段（尾段）中出现，全文分布 3-5 次，密度 2%-4%。**关键词在正文中出现时不要加粗，不要用 <strong> 包裹**
5. **配图** — 1 张产品图片，插入在第一章（引言）末尾或第二章末尾，图片标签只能有 src、alt、style，不得加 title/class/width/height。图下方加图注（图1：xxx）
6. **视频** — 如果有视频，放置在讲原理的章节（如第2章）末尾，输出 `{{PRODUCT_VIDEO_EMBED}}` 占位符，下方加说明（视频1：产品演示）
7. **表格** — 至少 1 个含表号标题的数据表格（表1：技术参数对比）
8. 产品以"解决方案/测试设备"方式提及，不要广告口吻
9. 不用 markdown 代码块
PROMPT;
    }

    // ==================== 英文 User Prompt ====================

    private function get_user_prompt_en($product, $keywords, $image_url, $video_url, $video_thumb, $video_platform, $word_min, $word_max) {
        $info = $this->format_product_info_en($product);
        $img_line = $image_url ? "Product image URL: {$image_url}" : '';
        $kw_line = $keywords ? "Target SEO Keyword (MUST appear in: H1 title, Abstract paragraph, at least 1 H2 heading, Conclusion paragraph, and 3-5 times throughout): {$keywords}" : '';

        // Video: provide platform-specific embed HTML
        if ($video_url) {
            $vid_line = "Product Video: Output the placeholder {{PRODUCT_VIDEO_EMBED}} where the video should appear. Do NOT write video HTML code yourself.";
        } else {
            $vid_line = '';
        }

        return <<<PROMPT
Write an industry technical article in strict academic paper format based on the following product information.

{$info}

{$kw_line}
{$img_line}
{$vid_line}

Word count: {$word_min}-{$word_max} words

Hard Requirements:
1. **ALL technical specs, model numbers, and specifications MUST be strictly based on the product data above. Do NOT fabricate or guess**
2. **First line MUST be an H1 title**: `<h1>Article Title (including the target SEO keyword)</h1>`
3. **Academic paper structure** (after H1, ALL sections required):
   - `<h2>Abstract</h2>` — 150-250 words summarizing background, methodology, and conclusions. **The Abstract MUST contain the target keyword**
   - `<p><strong>Keywords:</strong> xxx; xxx; xxx</p>` — 3-5 keywords
   - `<h2>1. Introduction</h2>` — industry background, existing challenges, objective
   - `<h2>2. xxx</h2>` — Technical principles (with H3 subsections e.g., 2.1)
   - `<h2>3. xxx</h2>` — Standards & testing methodology
   - `<h2>4. xxx</h2>` — Practical applications & case analysis
   - `<h2>5. Conclusion</h2>` — key findings, practical value, future outlook. **The Conclusion MUST contain the target keyword**
4. **SEO deployment** — Target keyword MUST appear in: H1 title, Abstract paragraph, ≥1 H2 heading, Conclusion paragraph, and 3-5 times throughout (density 2%-4%). **Do NOT bold or wrap keywords in <strong> when they appear in body text**
5. **Image** — 1 product image, insert at end of Chap 1 or 2. Only src, alt, style allowed — no title/class/width/height. Add figure caption (Fig. 1: Description)
6. **Video** — If a video is available, place at the end of the technical principles chapter (e.g., Chapter 2), output `{{PRODUCT_VIDEO_EMBED}}` placeholder, add caption (Video 1: Product Demo)
7. **Tables** — At least 1 with table number and title (Table 1: Technical Specifications)
8. Mention products as "testing solutions/equipment" naturally, avoid promotional language
9. No markdown code blocks
PROMPT;
    }

    // ==================== 产品信息格式化（中文） ====================

    private function format_product_info_zh($product) {
        $lines = array();
        $lines[] = "【产品名称】" . ($product['title'] ?? '');

        if (!empty($product['model'])) {
            $lines[] = "【产品型号】" . $product['model'];
        }

        if (!empty($product['lisun_cats']['category_name'])) {
            $lines[] = "【产品大类】" . $product['lisun_cats']['category_name'];
        }
        if (!empty($product['lisun_cats']['subcategory_name'])) {
            $lines[] = "【产品子类】" . $product['lisun_cats']['subcategory_name'];
        }

        if (!empty($product['categories'])) {
            $lines[] = "【标签分类】" . implode('、', $product['categories']);
        }

        if (!empty($product['description'])) {
            $desc = wp_strip_all_tags($product['description']);
            $lines[] = "【产品详细描述/规格（请严格基于此数据撰写，确保技术参数准确）】";
            $lines[] = $desc;
        }

        // 技术参数（不过滤长度，全传）
        if (!empty($product['meta'])) {
            $lines[] = "【产品附加属性】";
            foreach ($product['meta'] as $key => $value) {
                $val = is_array($value) ? implode(', ', $value) : (string) $value;
                $lines[] = "  - {$key}: " . wp_strip_all_tags($val);
            }
        }

        if (!empty($product['url'])) {
            $lines[] = "【产品链接】" . $product['url'];
        }

        return implode("\n", $lines);
    }

    // ==================== 产品信息格式化（英文） ====================

    private function format_product_info_en($product) {
        $lines = array();
        $lines[] = "[Product Name] " . ($product['title'] ?? '');

        if (!empty($product['model'])) {
            $lines[] = "[Model] " . $product['model'];
        }

        if (!empty($product['lisun_cats']['category_name'])) {
            $lines[] = "[Category] " . $product['lisun_cats']['category_name'];
        }
        if (!empty($product['lisun_cats']['subcategory_name'])) {
            $lines[] = "[Subcategory] " . $product['lisun_cats']['subcategory_name'];
        }

        if (!empty($product['categories'])) {
            $lines[] = "[Tags] " . implode(', ', $product['categories']);
        }

        if (!empty($product['description'])) {
            $desc = wp_strip_all_tags($product['description']);
            $lines[] = "[Product Detailed Description/Specs — BASE YOUR ARTICLE ON THIS DATA, ensure technical accuracy]";
            $lines[] = $desc;
        }

        if (!empty($product['meta'])) {
            $lines[] = "[Additional Product Attributes]";
            foreach ($product['meta'] as $key => $value) {
                $val = is_array($value) ? implode(', ', $value) : (string) $value;
                $lines[] = "  - {$key}: " . wp_strip_all_tags($val);
            }
        }

        if (!empty($product['url'])) {
            $lines[] = "[Product URL] " . $product['url'];
        }

        return implode("\n", $lines);
    }

    // ==================== 自定义模板渲染 ====================

    private function render_custom_template($template, $product, $keywords, $image_url, $language) {
        $video_url   = $product['video_url'] ?? '';
        $video_thumb = $product['video_thumb'] ?? '';

        // 一次性通过回调替换所有占位符，避免 str_replace 中值包含占位符导致的二次替换
        $result = preg_replace_callback(
            '/\{\{(title|model|category|subcategory|description|url|keywords|image_url|video_url|video_thumb|meta\.[a-zA-Z0-9_-]+)\}\}/',
            function ($m) use ($product, $keywords, $image_url, $video_url, $video_thumb) {
                switch ($m[1]) {
                    case 'title':       return $product['title'] ?? '';
                    case 'model':       return $product['model'] ?? '';
                    case 'category':    return $product['lisun_cats']['category_name'] ?? '';
                    case 'subcategory': return $product['lisun_cats']['subcategory_name'] ?? '';
                    case 'description': return wp_strip_all_tags($product['description'] ?? '');
                    case 'url':         return $product['url'] ?? '';
                    case 'keywords':    return $keywords;
                    case 'image_url':   return $image_url;
                    case 'video_url':   return $video_url;
                    case 'video_thumb': return $video_thumb;
                    default:
                        // meta.xxx
                        if (strpos($m[1], 'meta.') === 0) {
                            $key = substr($m[1], 5);
                            $value = $product['meta'][$key] ?? '';
                            if (is_array($value)) $value = implode(', ', $value);
                            return wp_strip_all_tags((string) $value);
                        }
                        return $m[0];
                }
            },
            $template
        );

        return $result;
    }
}
