<?php
// Prevent caching and enable Server-Sent Events (SSE)
header('Content-Type: text/event-stream');
header('Cache-Control: no-cache');
header('X-Accel-Buffering: no');
header('Connection: keep-alive');

function sendError($message) {
    echo json_encode(['error' => $message]);
    exit;
}

// 1. Load .env
$envFile = __DIR__ . '/.env';
if (!file_exists($envFile)) {
    sendError("Missing .env file");
}
$env = parse_ini_file($envFile);
$apiKey = $env['GEMINI_API_KEY'] ?? null;
if (!$apiKey) {
    sendError("Missing GEMINI_API_KEY in .env");
}

// 2. Read input from POST
$mode  = $_POST['mode']  ?? 'command';
$input = $_POST['input'] ?? '';

if (empty($input)) {
    sendError("Input is required");
}

// 3. Helper: read context/prompt files
function readFileContent($dir, $file) {
    $path = __DIR__ . '/' . $dir . '/' . $file;
    if (file_exists($path)) {
        return file_get_contents($path);
    }
    return "";
}

// 4. Helper: extract field values from the structured form input string
function extractField($input, $label) {
    $pattern = '/^' . preg_quote($label, '/') . ':\s*(.*)$/im';
    if (preg_match($pattern, $input, $m)) {
        return trim($m[1]);
    }
    return '';
}

$pageType     = extractField($input, 'Page Type');
$industry     = extractField($input, 'Industry');
$clientName   = extractField($input, 'Client Name');
$location     = extractField($input, 'Location');
$primaryKw    = extractField($input, 'Primary Keyword');
$secondaryKw  = extractField($input, 'Secondary Keywords');
$kwIntent     = extractField($input, 'Keyword Intent');
$services     = extractField($input, 'Services / Offerings');
$diffs        = extractField($input, 'Differentiators');
$contentTone  = extractField($input, 'Content Tone');
$toneNotes    = extractField($input, 'Tone Notes');
$wordCount    = extractField($input, 'Word Count Target');
$contentDepth = extractField($input, 'Content Depth');
$specialReqs  = extractField($input, 'Special Requirements');

// 5. Content depth instruction
$depthInstruction = '';
switch ($contentDepth) {
    case 'Detailed':
        $depthInstruction = "Write 30% longer than the default word count. Add more examples, proof points, and process detail.";
        break;
    case 'Pillar / Long-form':
        $depthInstruction = "Write 60% longer than the default. This is a pillar page — maximum depth, comprehensive coverage, multiple H2 sections.";
        break;
    default:
        $depthInstruction = "Write to the default word count for this page type.";
}

// 5b. Extract word count target numbers
$wordCountTarget = null;
$wordCountMin = null;
$wordCountMax = null;

if (!empty($wordCount) && preg_match_all('/\d+/', $wordCount, $matches)) {
    // If multiple numbers are in the string (e.g. 500-800), take the largest one
    $numbers = array_map('intval', $matches[0]);
    $wordCountTarget = max($numbers);
    $wordCountMin = round($wordCountTarget * 0.92);
    $wordCountMax = round($wordCountTarget * 1.08);
}

// 6. Gemini Vision pre-call — extract structural info from design reference screenshot
$designStructure  = '';
$designRefFailed  = false;

$designRefBase64 = $_POST['design_ref_base64'] ?? '';
$designRefMime   = $_POST['design_ref_mime']   ?? '';
$allowedMimes    = ['image/png', 'image/jpeg', 'image/webp'];

if (!empty($designRefBase64) && in_array($designRefMime, $allowedMimes)) {

    $preCallPrompt = "You are a design analyst. Analyse this screenshot of a web page.

Your job is ONLY to extract structural and layout information. Do NOT extract, reference, or describe any actual text content, headings, copy, or messaging from the page.

Return ONLY the following in plain text:

1. SECTION COUNT: How many distinct content sections are visible (hero, feature blocks, testimonials, FAQ etc.) — give a number and a one-word label for each (e.g. 1. Hero, 2. Features, 3. Testimonials)

2. SECTION LENGTH DISTRIBUTION: For each section, estimate what percentage of the total page length it occupies. Express as a percentage. Example: Hero 15%, Features 30%, Testimonials 20%, FAQ 25%, CTA 10%.

3. LAYOUT PATTERN: For each section describe only the layout pattern — single column, two column, card grid (3-col), card grid (2-col), full width banner, numbered list, icon list. Do not describe any content.

4. ESTIMATED TOTAL LENGTH: Short page (under 600 words) / Medium page (600-1000 words) / Long page (1000-1500 words) / Pillar page (1500+ words).

Do not mention any brand names, headings, copy, images, colors, or any actual content visible in the screenshot. Structure only.";

    $vision_endpoint = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.0-flash:generateContent?key=' . $apiKey;

    $vision_body = json_encode([
        'contents' => [[
            'parts' => [
                [
                    'inlineData' => [
                        'mimeType' => $designRefMime,
                        'data'     => $designRefBase64
                    ]
                ],
                ['text' => $preCallPrompt]
            ]
        ]],
        'generationConfig' => [
            'temperature' => 0.1,
            'maxOutputTokens' => 500
        ]
    ]);

    $preCallCh = curl_init($vision_endpoint);
    curl_setopt($preCallCh, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($preCallCh, CURLOPT_POST, true);
    curl_setopt($preCallCh, CURLOPT_POSTFIELDS, $vision_body);
    curl_setopt($preCallCh, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json'
    ]);
    curl_setopt($preCallCh, CURLOPT_TIMEOUT, 30);

    $preCallResult = curl_exec($preCallCh);
    $preCallError  = curl_errno($preCallCh);
    curl_close($preCallCh);

    file_put_contents(__DIR__ . '/vision_debug.log', "Result:\n$preCallResult\nError:\n$preCallError\n");

    if (!$preCallError && $preCallResult) {
        $preCallJson = json_decode($preCallResult, true);
        $extracted   = $preCallJson['candidates'][0]['content']['parts'][0]['text'] ?? '';
        if (!empty(trim($extracted))) {
            $designStructure = trim($extracted);
        } else {
            $designRefFailed = true;
        }
    } else {
        $designRefFailed = true;
    }
}

// 7. Build the full structured main prompt
$fullPrompt = "";

$systemPrompt = readFileContent('context', 'system_prompt.md');
if ($systemPrompt) $fullPrompt .= "=== SYSTEM ROLE ===\n$systemPrompt\n\n";

$fullPrompt .= <<<EOT
=== HUMAN WRITING PROTOCOL — MANDATORY ===

Your output will be tested by AI detection tools (GPTZero, Originality.ai, Copyleaks).
The AI score must test below 20%. To achieve this, follow every rule below without exception:

SENTENCE VARIETY:
- Mix short punchy sentences (under 10 words) with longer ones (20-30 words). Never write 3 sentences of the same length in a row.
- Start at least 3 sentences per section with something other than "The", "This", "Our", "We", or "It".
- Use sentence fragments occasionally for emphasis. Like this.
- Vary paragraph length: one 1-sentence paragraph, one 3-sentence paragraph, one 4-sentence paragraph per section minimum.

WORD CHOICE:
- Replace every instance of these AI-signature words with human alternatives:
  "utilize" → "use", "leverage" → "use" or "apply",
  "seamlessly" → cut it entirely, "robust" → "strong" or "reliable",
  "streamline" → "simplify" or "speed up", "cutting-edge" → cut it,
  "comprehensive" → "complete" or "thorough", "empower" → cut it,
  "ensure" → "make sure", "facilitate" → "help" or "make easier",
  "innovative" → cut it or be specific about what the innovation actually is,
  "tailored" → "built for" or "designed for", "scalable" → be specific about scale,
  "solution" → name what it actually is, "ecosystem" → cut it entirely.
- Use contractions naturally: you'll, we've, it's, don't, that's, here's.
- Use "and" to start sentences occasionally.
- Include at least one specific number, stat, or real detail per section — not vague claims.

RHYTHM AND NATURALNESS:
- Read each paragraph aloud mentally. If it sounds like a brochure, rewrite it.
- Avoid lists of exactly 3 items everywhere — sometimes use 2, sometimes 4.
- After a technical or data-heavy sentence, follow with a plain conversational one.
- Use rhetorical questions sparingly — maximum 1 per page.
- Avoid ending every section with a CTA sentence. Only the final section ends with a CTA.

STRUCTURAL NATURALNESS:
- Do not make every heading parallel in structure (e.g. "How We Do X / Why We Do X / What We Do"). Mix heading styles.
- Occasionally acknowledge a trade-off or limitation honestly — it reads as more credible and human.
- Do not use em dashes (—) anywhere.
- Do not open any paragraph with "In today's [adjective] world" or "In the ever-evolving landscape of".

EOT;
$fullPrompt .= "\n\n";

$geoOptimisation = <<<EOT
=== GEO OPTIMISATION — LLM SEARCH VISIBILITY ===

This content must be optimised for Generative Engine Optimisation (GEO) — meaning it must be structured so AI tools like ChatGPT, Gemini, Perplexity, and Claude surface it when answering relevant queries.

ENTITY CLARITY:
- Name the business, location, service, and primary audience explicitly in the first 150 words. Do not assume the reader knows who this is for.
- Use the full service name at least once in its complete form (e.g. "packers and movers in Baner, Pune" not just "movers").
- Include at least one specific geographic reference in the first paragraph if location is provided.

QUESTION-ANSWER STRUCTURE:
- At least one H2 must be phrased as a question that a user would type into an AI search tool.
- The paragraph immediately following that H2 must directly answer the question in the first sentence — no preamble.
- Include a FAQ section with exactly 6 questions. Each FAQ answer must start with a direct answer in the first sentence (not "Great question" or "It depends").

STRUCTURED DATA SIGNALS:
- Include at least one comparison or contrast (e.g. "Unlike X, we do Y") — LLMs use contrast patterns as evidence of specificity.
- Include at least one specific number, metric, or timeframe per major section — vague claims are ignored by LLMs as low-confidence signals.
- Use consistent entity names throughout — do not alternate between abbreviations and full names (e.g. don't use "Maxwell" in one paragraph and "Maxwell Relocations" in another).

CITATION-WORTHINESS:
- Write at least one sentence per page that is specific enough to be quoted as a fact or recommendation. Examples: "Most [city] moves involving a 2BHK take between 4 and 7 hours depending on floor access and distance." — this is citable. "We offer fast and reliable service." — this is not.
- Avoid hedging language that reduces confidence: "may", "might", "could possibly", "in some cases" — unless medically or legally required.
EOT;
$fullPrompt .= $geoOptimisation . "\n\n";

$businessContext = readFileContent('context', 'business_context_profile.json');
if ($businessContext) $fullPrompt .= "=== BUSINESS CONTEXT ===\n$businessContext\n\n";

$icpProfile = readFileContent('context', 'icp_profile.json');
if ($icpProfile) $fullPrompt .= "=== AUDIENCE PSYCHOLOGY ===\n$icpProfile\n\n";

$brandVoice = readFileContent('context', 'brand_voice_profile.json');
if ($brandVoice) $fullPrompt .= "=== BRAND VOICE ===\n$brandVoice\n\n";

$industryModules = readFileContent('context', 'industry_modules.json');
if ($industryModules) $fullPrompt .= "=== INDUSTRY MODULE ===\n$industryModules\n\n";

$pageArchs = readFileContent('prompts', 'page_type_architectures.md');
if ($pageArchs) $fullPrompt .= "=== PAGE ARCHITECTURES ===\n$pageArchs\n\n";

$contentExamples = readFileContent('prompts', 'content_examples.md');
if ($contentExamples) $fullPrompt .= "=== CONTENT EXAMPLES ===\n$contentExamples\n\n";

$qualityControl = readFileContent('prompts', 'quality_control.json');
if ($qualityControl) $fullPrompt .= "=== QUALITY RULES ===\n$qualityControl\n\n";

// Append design structure block if pre-call succeeded
if (!empty($designStructure)) {
    $fullPrompt .= "=== DESIGN STRUCTURE REFERENCE (from uploaded screenshot) ===\n";
    $fullPrompt .= "NOTE: This was extracted from a visual screenshot. It contains ZERO content reference.\n";
    $fullPrompt .= "It is used ONLY to match section layout, proportional length, and structural pattern.\n\n";
    $fullPrompt .= $designStructure . "\n\n";
    $fullPrompt .= "MANDATORY STRUCTURE RULES:\n";
    $fullPrompt .= "- Match the section count exactly. If the reference has 6 sections, your output has 6 sections.\n";
    $fullPrompt .= "- Distribute your word count proportionally across sections matching the percentages above.\n";
    $fullPrompt .= "  Example: if Hero is 15% and your target is 800 words, the Hero section gets ~120 words.\n";
    $fullPrompt .= "- Match the layout pattern per section (single col, card grid etc.) in your content structure recommendations.\n";
    $fullPrompt .= "- Do NOT add extra sections beyond what the reference shows — unless the page type architecture requires it, in which case prefix the heading with [NEW SECTION].\n";
    $fullPrompt .= "- If the reference is a Medium page (600-1000 words) and the user has set 800 words — that confirms the target. Do not write more.\n";
    $fullPrompt .= "- The screenshot contains NO usable content. Do not attempt to replicate any text, headings, or copy from it.\n\n";
}

// USER REQUEST
$fullPrompt .= "=== USER REQUEST ===\n";
if ($mode === 'form') {
    $fullPrompt .= "Mode: form\n";
    $fullPrompt .= "Page Type: $pageType\n";
    $fullPrompt .= "Industry: $industry\n";
    $fullPrompt .= "Client Name: $clientName\n";
    $fullPrompt .= "Location: $location\n";
    $fullPrompt .= "Primary Keyword: $primaryKw\n";
    $fullPrompt .= "Secondary Keywords: $secondaryKw\n";
    $fullPrompt .= "Keyword Intent: $kwIntent\n";
    $fullPrompt .= "Services / Offerings: $services\n";
    $fullPrompt .= "Differentiators: $diffs\n";
    $fullPrompt .= "Content Tone: $contentTone\n";
    $fullPrompt .= "Tone Notes: $toneNotes\n";
    $fullPrompt .= "Word Count Target: $wordCount\n";
    $fullPrompt .= "Content Depth: $contentDepth — $depthInstruction\n";
    $fullPrompt .= "Special Requirements: $specialReqs\n";
    
    if ($wordCountTarget) {
        $hardCeiling = round($wordCountTarget * 1.08);
        $hardFloor = round($wordCountTarget * 0.92);
        
        $fullPrompt .= "\nWORD COUNT RULE — NON-NEGOTIABLE:\n";
        $fullPrompt .= "Target: $wordCountTarget words exactly.\n";
        $fullPrompt .= "Hard ceiling: $hardCeiling words.\n";
        $fullPrompt .= "Hard floor: $hardFloor words.\n\n";
        $fullPrompt .= "Before writing a single word of content, divide the target across sections:\n";
        $fullPrompt .= "- Calculate how many sections the page has based on the page type architecture.\n";
        $fullPrompt .= "- Divide the target word count equally across sections as a starting budget.\n";
        $fullPrompt .= "- Each section must stay within its budget. Do not borrow from other sections.\n";
        $fullPrompt .= "- Example: 800 words, 6 sections = ~133 words per section maximum.\n\n";
        $fullPrompt .= "When you finish writing, count every word silently.\n";
        $fullPrompt .= "If you are over the ceiling — delete sentences from the longest section first.\n";
        $fullPrompt .= "If you are still over — shorten bullet points to one line each.\n";
        $fullPrompt .= "If you are still over — remove the least essential paragraph entirely.\n";
        $fullPrompt .= "Do NOT add any section to make up length if you are under the floor.\n";
        $fullPrompt .= "A shorter page that reads well is better than a longer page that hits the target.\n\n";
        $fullPrompt .= "Output the word count on the very last line of your response in this exact format:\n";
        $fullPrompt .= "[WORDCOUNT:XXX]\n";
    }

    if (!empty($primaryKw)) {
        $max_keyword_uses = $wordCountTarget ? max(2, floor(($wordCountTarget / 100) * 2)) : 10;
        $fullPrompt .= "\n=== KEYWORD RULES — MANDATORY ===\n";
        $fullPrompt .= "Primary keyword: \"$primaryKw\"\n";
        if (!empty($secondaryKw)) $fullPrompt .= "Secondary keywords: $secondaryKw\n";
        if (!empty($kwIntent)) $fullPrompt .= "Keyword intent: $kwIntent\n\n";
        $fullPrompt .= "DENSITY RULE:\n";
        $fullPrompt .= "- Total keyword density must not exceed 2% of the total word count.\n";
        if ($wordCountTarget) {
            $fullPrompt .= "- For a $wordCountTarget word page, maximum keyword instances (primary + secondary combined) = $max_keyword_uses.\n";
        }
        $fullPrompt .= "- Primary keyword must appear in: H1, first 100 words, at least one H2 or H3, and naturally within body copy.\n";
        $fullPrompt .= "- Primary keyword must NOT appear more than once per 150 words on average.\n";
        $fullPrompt .= "- Secondary keywords: use each one 1-2 times maximum. Place them in subheadings or mid-paragraph naturally.\n";
        $fullPrompt .= "- Never place the primary keyword in consecutive sentences.\n";
        $fullPrompt .= "- Never end a sentence with the primary keyword just to place it.\n";
        $fullPrompt .= "- If a sentence reads unnaturally because of a keyword, rewrite the sentence — keyword placement never overrides natural reading.\n";
        $fullPrompt .= "- Read every sentence containing a keyword out loud. If it sounds forced, rewrite it.\n";
    }
} else {
    $fullPrompt .= "Mode: command\n$input\n";
}
$fullPrompt .= "\nNow generate the complete page content following all system rules above.";

// 8. Main generation call (non-streaming)
$url = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent?key=' . $apiKey;

$data = [
    'contents' => [
        [
            'role'  => 'user',
            'parts' => [
                ['text' => $fullPrompt]
            ]
        ]
    ]
];

// If pre-call failed, emit a notice as the first SSE comment before streaming
if ($designRefFailed) {
    $errDetail = "content generated without structural reference.";
    if (!empty($preCallJson['error']['message'])) {
        $errDetail = "API Error: " . $preCallJson['error']['message'];
    } elseif ($preCallError) {
        $errDetail = "CURL Error: " . $preCallError;
    }
    
    echo "data: " . json_encode([
        'candidates' => [[
            'content' => ['parts' => [['text' => "\n\n> ℹ️ **Design reference could not be processed** — $errDetail\n\n"]]]
        ]]
    ]) . "\n\n";
    if (ob_get_level() > 0) ob_flush();
    flush();
}

$ch = curl_init($url);
curl_setopt($ch, CURLOPT_HTTPHEADER,    ['Content-Type: application/json']);
curl_setopt($ch, CURLOPT_POST,           1);
curl_setopt($ch, CURLOPT_POSTFIELDS,     json_encode($data));
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_TIMEOUT, 60);

$firstPassResult = curl_exec($ch);
if (curl_errno($ch)) {
    echo "data: " . json_encode(['error' => curl_error($ch)]) . "\n\n";
    if (ob_get_level() > 0) ob_flush();
    flush();
    exit;
}
curl_close($ch);

$firstPassJson = json_decode($firstPassResult, true);
$assembled_content = $firstPassJson['candidates'][0]['content']['parts'][0]['text'] ?? '';

if (empty($assembled_content)) {
    echo "data: " . json_encode(['error' => 'Failed to generate initial content']) . "\n\n";
    if (ob_get_level() > 0) ob_flush();
    flush();
    exit;
}

// 9. Two-pass humanisation call (non-streaming)
$humanise_prompt = "You are a professional human editor. Rewrite the content below to make it undetectable by AI detection tools like GPTZero, Originality.ai, and Copyleaks. The target AI score is below 20%.

RULES FOR REWRITING:
- Keep every fact, every section, every heading, and every piece of information exactly the same.
- Do not add new sections, do not remove sections, do not change the word count by more than 5%.
- Do not change the meaning of any sentence.

WHAT TO CHANGE:
1. Sentence rhythm: vary sentence length aggressively. Follow a long sentence with a very short one. Then medium. Never three sentences of the same length in a row.
2. Replace every instance of these words with natural alternatives:
   utilize→use, leverage→apply or use, seamlessly→without friction or remove it,
   robust→strong or reliable, streamline→simplify, cutting-edge→remove it,
   comprehensive→complete or thorough, empower→help or let,
   ensure→make sure, facilitate→help, innovative→remove or be specific,
   tailored→built for, scalable→remove or be specific about scale,
   solution→name what it actually is, ecosystem→remove entirely,
   delve→get into, pivotal→important or key, crucial→important,
   it is worth noting→remove this phrase, it is important to note→remove this phrase.
3. Add contractions wherever grammatically natural: you'll, we've, it's, don't, that's, here's, they're.
4. Start at least 4 sentences in the entire piece with something other than The/This/Our/We/It.
5. Add one sentence fragment per major section for rhythm. Like this.
6. After every 2-3 formal or data-heavy sentences, add one short conversational sentence.
7. Do not use em dashes anywhere. Use commas or rewrite.
8. Do not open any paragraph with In today's, Now more than ever, In the digital age.

Return ONLY the rewritten content. No explanation, no preamble, no sign-off.

CONTENT TO REWRITE:
" . $assembled_content;

$humanise_body = json_encode([
    'contents' => [[
        'parts' => [['text' => $humanise_prompt]]
    ]],
    'generationConfig' => [
        'temperature' => 0.9,
        'topP' => 0.95,
        'topK' => 40
    ]
]);

$ch2 = curl_init($url);
curl_setopt($ch2, CURLOPT_HTTPHEADER,    ['Content-Type: application/json']);
curl_setopt($ch2, CURLOPT_POST,           1);
curl_setopt($ch2, CURLOPT_POSTFIELDS,     $humanise_body);
curl_setopt($ch2, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch2, CURLOPT_TIMEOUT, 60);

$secondPassResult = curl_exec($ch2);
if (curl_errno($ch2)) {
    echo "data: " . json_encode(['error' => curl_error($ch2)]) . "\n\n";
    if (ob_get_level() > 0) ob_flush();
    flush();
    exit;
}
curl_close($ch2);

$secondPassJson = json_decode($secondPassResult, true);
$full_output = $secondPassJson['candidates'][0]['content']['parts'][0]['text'] ?? $assembled_content;

preg_match('/\[WORDCOUNT:(\d+)\]/', $full_output, $wc_matches);
$reported_word_count = $wc_matches[1] ?? null;
// Strip the tag from the output before sending to browser
$full_output = preg_replace('/\[WORDCOUNT:\d+\]\s*/', '', $full_output);

// Chunk output manually over SSE to simulate streaming and satisfy the UI
$chunkSize = 100;
$len = strlen($full_output);
for ($i = 0; $i < $len; $i += $chunkSize) {
    $chunk = substr($full_output, $i, $chunkSize);
    echo "data: " . json_encode(['candidates' => [['content' => ['parts' => [['text' => $chunk]]]]]]) . "\n\n";
    if (ob_get_level() > 0) ob_flush();
    flush();
    usleep(25000); // 25ms pause for visual streaming effect
}

if ($reported_word_count !== null) {
    echo "event: wordcount\n";
    echo "data: " . $reported_word_count . "\n\n";
    if (ob_get_level() > 0) ob_flush();
    flush();
}
?>
