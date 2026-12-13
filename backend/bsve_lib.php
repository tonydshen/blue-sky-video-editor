<?php
/**
 * bsve_lib.php - Blue Sky Video Editor: render planning and FFmpeg assembly.
 *
 * The pipeline is:
 *   job.json  ->  Claude produces a render plan (JSON)
 *             ->  bsve_validate_plan() clamps it to known-safe values
 *             ->  bsve_build_ffmpeg_args() turns it into an argv array
 *             ->  bsve_run() executes it (no shell, so nothing is interpolated)
 *
 * Claude's output is never trusted. Every field is whitelisted or clamped in
 * bsve_validate_plan(), and all user text reaches FFmpeg through drawtext
 * textfile= sidecar files rather than through the filter string.
 */

require_once __DIR__ . '/bsve_config.php';

/** Transitions we accept. These are the FFmpeg xfade transition names. */
const BSVE_TRANSITIONS = [
    'fade', 'dissolve', 'wipeleft', 'wiperight', 'wipeup', 'wipedown',
    'slideleft', 'slideright', 'slideup', 'slidedown',
    'circleopen', 'circleclose', 'smoothleft', 'smoothright', 'radial',
];

const BSVE_POSITIONS = ['top', 'bottom', 'left', 'right'];

function bsve_log(string $jobDir, string $msg): void
{
    file_put_contents(
        $jobDir . '/render.log',
        '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n",
        FILE_APPEND
    );
}

/**
 * Run a command as an argv array. No shell is involved, so no user or model
 * supplied value can ever be interpreted as a shell token.
 *
 * @param string[] $argv
 */
function bsve_run(array $argv, ?string &$output = null, int $timeout = 3600): int
{
    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open($argv, $descriptors, $pipes);
    if (!is_resource($proc)) {
        $output = 'failed to start: ' . $argv[0];
        return 127;
    }

    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $output = '';
    $deadline = time() + $timeout;
    while (true) {
        $status = proc_get_status($proc);
        $output .= stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        if (!$status['running']) {
            break;
        }
        if (time() > $deadline) {
            proc_terminate($proc, 9);
            $output .= "\ntimed out after {$timeout}s";
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
            return 124;
        }
        usleep(200000);
    }

    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);

    return $status['exitcode'];
}

/** Duration of a media file in seconds, or 0.0 if it cannot be read. */
function bsve_probe_duration(string $file): float
{
    $code = bsve_run([
        BSVE_FFPROBE, '-v', 'error',
        '-show_entries', 'format=duration',
        '-of', 'default=noprint_wrappers=1:nokey=1',
        $file,
    ], $out, 60);

    return $code === 0 ? (float) trim((string) $out) : 0.0;
}

function bsve_clamp(float $value, float $min, float $max): float
{
    return max($min, min($max, $value));
}

/**
 * The plan we fall back to if the Claude call fails for any reason. The user's
 * own choices are honoured verbatim — the render still happens, it just isn't
 * AI-polished.
 */
function bsve_default_plan(array $job): array
{
    $clips = [];
    foreach ($job['clips'] as $i => $clip) {
        $clips[] = [
            'source_index' => $i,
            'text'         => $clip['text'],
            'position'     => $clip['position'],
            'font_size'    => 40,
            'transition_after' => $clip['transition_after'] ?? '',
        ];
    }

    $endingLines = array_values(array_filter([
        $job['ending']['message'],
        $job['ending']['credits'] ? 'Created by ' . $job['ending']['credits'] : '',
        $job['ending']['copyright'],
        $job['ending']['disclaimer'],
    ], static fn ($line) => trim((string) $line) !== ''));

    return [
        'cover' => [
            'title'        => $job['cover']['title'],
            'subtitle'     => $job['cover']['subtitle'],
            'duration_sec' => 3.0,
        ],
        'clips'      => $clips,
        'transition' => ['style' => $job['transition'], 'duration_sec' => 1.0],
        'ending'     => ['lines' => $endingLines, 'duration_sec' => 5.0],
        'audio'      => ['fade_in_sec' => 1.5, 'fade_out_sec' => 2.5],
    ];
}

/**
 * Ask Claude to plan the edit. Returns the raw decoded JSON plan.
 *
 * Claude decides: the on-screen caption wording, where each caption sits, the
 * transition style and length, the cover and ending copy, and the audio fades.
 * It works from what the user typed, plus each clip's measured duration.
 */
function bsve_request_plan(array $job, string $apiKey): array
{
    $client = new Anthropic\Client(apiKey: $apiKey);

    $schema = [
        'type'                 => 'object',
        'additionalProperties' => false,
        'required'             => ['cover', 'clips', 'transition', 'ending', 'audio'],
        'properties'           => [
            'cover' => [
                'type'                 => 'object',
                'additionalProperties' => false,
                'required'             => ['title', 'subtitle', 'duration_sec'],
                'properties'           => [
                    'title'        => ['type' => 'string'],
                    'subtitle'     => ['type' => 'string'],
                    'duration_sec' => ['type' => 'number'],
                ],
            ],
            'clips' => [
                'type'  => 'array',
                'items' => [
                    'type'                 => 'object',
                    'additionalProperties' => false,
                    'required'             => ['source_index', 'text', 'position', 'font_size'],
                    'properties'           => [
                        'source_index' => ['type' => 'integer'],
                        'text'         => ['type' => 'string'],
                        'position'     => ['type' => 'string', 'enum' => BSVE_POSITIONS],
                        'font_size'    => ['type' => 'integer'],
                    ],
                ],
            ],
            'transition' => [
                'type'                 => 'object',
                'additionalProperties' => false,
                'required'             => ['style', 'duration_sec'],
                'properties'           => [
                    'style'        => ['type' => 'string', 'enum' => BSVE_TRANSITIONS],
                    'duration_sec' => ['type' => 'number'],
                ],
            ],
            'ending' => [
                'type'                 => 'object',
                'additionalProperties' => false,
                'required'             => ['lines', 'duration_sec'],
                'properties'           => [
                    'lines'        => ['type' => 'array', 'items' => ['type' => 'string']],
                    'duration_sec' => ['type' => 'number'],
                ],
            ],
            'audio' => [
                'type'                 => 'object',
                'additionalProperties' => false,
                'required'             => ['fade_in_sec', 'fade_out_sec'],
                'properties'           => [
                    'fade_in_sec'  => ['type' => 'number'],
                    'fade_out_sec' => ['type' => 'number'],
                ],
            ],
        ],
    ];

    $system = <<<'SYS'
You are the video editor for Blue Sky Video Editor. Users have no editing
experience, so you make the craft decisions they cannot.

Produce a render plan for a short movie assembled from the user's clips.

Rules:
- Keep every clip, in the order given. Set source_index to the clip's index.
- Captions: clean up the user's text (fix typos and casing, trim to something
  readable on screen — aim for under 60 characters). If a clip has no text,
  leave it empty rather than inventing a caption. Never add facts you were not
  given.
- Honour the user's requested caption position unless it would collide with the
  meaning of the shot; the user's choice is a strong default.
- project_description is background the user wrote about the project. Use it
  only to inform the cover subtitle and wording; never invent facts from it.
- Honour the user's requested transition style (a user's per-clip choices are
  applied separately, so just pick the default style and duration). Choose its duration: shorter
  (0.4-0.8s) for short or fast-cut clips, longer (1-1.5s) for slow scenic ones.
  The transition must be shorter than the shortest clip.
- font_size: 32-56. Larger for short captions, smaller for long ones.
- Cover: a title (and subtitle if it helps) that suits the material. Show it
  long enough to read, 2.5-4s. The title must never be empty — if the user gave
  you nothing to work with, title-case their project title rather than
  inventing details about the footage. The subtitle may be empty.
- Ending: one line per entry. Lead with the closing message, then credits,
  copyright, and any disclaimer the user supplied. Do not invent credits,
  copyright holders, or disclaimers. 3-6s.
- Audio fades: gentle fade in, and a fade out that lands on the ending card.

Return only the render plan.
SYS;

    $userMessage = json_encode([
        'project_title'   => $job['project_title'],
        'project_description' => $job['description'] ?? '',
        'requested_transition' => $job['transition'],
        'cover'           => $job['cover'],
        'ending'          => $job['ending'],
        'clips'           => array_map(static fn ($c) => [
            'index'        => $c['index'],
            'text'         => $c['text'],
            'position'     => $c['position'],
            'duration_sec' => round($c['duration_sec'], 2),
        ], $job['clips']),
        'has_soundtrack'  => $job['soundtrack'] !== null,
        'total_video_sec' => round(array_sum(array_column($job['clips'], 'duration_sec')), 2),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

    $message = $client->messages->create(
        model: BSVE_MODEL,
        maxTokens: 8000,
        system: $system,
        thinking: ['type' => 'adaptive'],
        outputConfig: [
            'effort' => 'medium',
            'format' => ['type' => 'json_schema', 'schema' => $schema],
        ],
        messages: [[
            'role'    => 'user',
            'content' => "Here is the project. Plan the edit.\n\n" . $userMessage,
        ]],
    );

    if ($message->stopReason === 'refusal') {
        throw new RuntimeException('The model declined to plan this project.');
    }

    foreach ($message->content as $block) {
        if (($block->type ?? '') === 'text') {
            $plan = json_decode($block->text, true);
            if (is_array($plan)) {
                return $plan;
            }
        }
    }

    throw new RuntimeException('No render plan in the model response.');
}

/**
 * Clamp an arbitrary decoded plan into something we are willing to execute.
 * Anything missing or out of range falls back to the user's own choice.
 */
function bsve_validate_plan(array $raw, array $job): array
{
    $clipCount = count($job['clips']);
    $shortest  = min(array_column($job['clips'], 'duration_sec'));

    // --- Clips: one entry per uploaded clip, in the plan's order, no dupes. ---
    $clips = [];
    $seen  = [];
    foreach ($raw['clips'] ?? [] as $c) {
        $idx = filter_var($c['source_index'] ?? null, FILTER_VALIDATE_INT);
        if ($idx === false || $idx < 0 || $idx >= $clipCount || isset($seen[$idx])) {
            continue;
        }
        $seen[$idx] = true;

        $position = $c['position'] ?? '';
        if (!in_array($position, BSVE_POSITIONS, true)) {
            $position = $job['clips'][$idx]['position'];
        }

        $clips[] = [
            'source_index' => $idx,
            'text'         => bsve_cut(trim((string) ($c['text'] ?? '')), 120),
            'position'     => $position,
            'font_size'    => (int) bsve_clamp((float) ($c['font_size'] ?? 40), 20, 72),
            // The user's own per-gap choice always wins over the model's.
            'transition_after' => $job['clips'][$idx]['transition_after'] ?? '',
        ];
    }

    // Any clip the model dropped is appended with the user's own settings —
    // the user uploaded it, so it ships.
    for ($i = 0; $i < $clipCount; $i++) {
        if (!isset($seen[$i])) {
            $clips[] = [
                'source_index' => $i,
                'text'         => bsve_cut($job['clips'][$i]['text'], 120),
                'position'     => $job['clips'][$i]['position'],
                'font_size'    => 40,
                'transition_after' => $job['clips'][$i]['transition_after'] ?? '',
            ];
        }
    }

    if ($clips === []) {
        throw new RuntimeException('Plan contains no usable clips.');
    }

    // --- Transition: whitelist the style, and keep it shorter than the
    // shortest clip or xfade will produce garbage. ---
    $style = $raw['transition']['style'] ?? '';
    if (!in_array($style, BSVE_TRANSITIONS, true)) {
        $style = in_array($job['transition'], BSVE_TRANSITIONS, true)
            ? $job['transition']
            : 'wipeleft';
    }
    $transitionMax = max(0.2, min(2.0, $shortest * 0.5));
    $transitionDur = bsve_clamp((float) ($raw['transition']['duration_sec'] ?? 1.0), 0.2, $transitionMax);

    // --- Ending lines. ---
    $lines = [];
    foreach (array_slice((array) ($raw['ending']['lines'] ?? []), 0, 8) as $line) {
        $line = bsve_cut(trim((string) $line), 120);
        if ($line !== '') {
            $lines[] = $line;
        }
    }
    if ($lines === []) {
        $lines = ['Thanks for watching!'];
    }

    // The cover title must never end up empty, or the render opens with a blank
    // card. Fall back through the user's own title, the project title, and
    // finally a generic one. Note ?? is not enough here: the model can return
    // an empty string, which ?? happily accepts.
    $coverTitle = '';
    foreach ([
        $raw['cover']['title'] ?? '',
        $job['cover']['title'] ?? '',
        $job['project_title'] ?? '',
        'My Video',
    ] as $candidate) {
        $candidate = trim((string) $candidate);
        if ($candidate !== '') {
            $coverTitle = $candidate;
            break;
        }
    }

    return [
        'cover' => [
            'title'        => bsve_cut($coverTitle, 80),
            'subtitle'     => bsve_cut(trim((string) ($raw['cover']['subtitle'] ?? '')), 100),
            'duration_sec' => bsve_clamp((float) ($raw['cover']['duration_sec'] ?? 3.0), 1.5, 10.0),
        ],
        'clips'      => $clips,
        'transition' => ['style' => $style, 'duration_sec' => $transitionDur],
        'ending'     => [
            'lines'        => $lines,
            'duration_sec' => bsve_clamp((float) ($raw['ending']['duration_sec'] ?? 5.0), 2.0, 15.0),
        ],
        'audio' => [
            'fade_in_sec'  => bsve_clamp((float) ($raw['audio']['fade_in_sec'] ?? 1.5), 0.0, 10.0),
            'fade_out_sec' => bsve_clamp((float) ($raw['audio']['fade_out_sec'] ?? 2.5), 0.0, 10.0),
        ],
    ];
}

/**
 * Write text to a sidecar file and return the path. Using drawtext's textfile=
 * option keeps user text out of the filter string entirely, so quotes, colons,
 * commas and newlines in a caption cannot break (or escape) the filter graph.
 */
function bsve_text_file(string $dir, string $name, string $text): string
{
    $path = $dir . '/' . $name . '.txt';
    file_put_contents($path, $text);
    return $path;
}

/**
 * The filter(s) that draw a caption at one of the four named positions,
 * returned as a comma-joined string for a linear filter chain.
 *
 * Top and bottom captions are ordinary drawtext. drawtext cannot rotate text,
 * so the side captions turn the whole frame, write the caption across the top
 * of the turned frame, and turn it back:
 *   left  - reads upward   (frame turned clockwise, text, turned back)
 *   right - reads downward (frame turned counter-clockwise, text, turned back)
 * A side caption can only be as long as the frame is tall, so its font is
 * shrunk to fit long text.
 */
function bsve_drawtext(string $textPath, string $position, int $fontSize, string $text = '', int $frameH = 720): string
{
    $margin = 48;
    $box = 'fontcolor=white:box=1:boxcolor=black@0.45:boxborderw=14';
    $draw = static fn (int $size, string $xy): string => sprintf(
        'drawtext=fontfile=%s:textfile=%s:%s:fontsize=%d:%s',
        BSVE_FONT, $textPath, $box, $size, $xy
    );

    if ($position === 'left' || $position === 'right') {
        // Room along the frame's height, less margins and the box padding.
        $room = $frameH - 2 * $margin - 28;
        $chars = max(1, function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text));
        $size = (int) max(18, min($fontSize, floor($room / ($chars * 0.68))));
        $caption = $draw($size, "x=(w-text_w)/2:y={$margin}");
        // transpose=1 turns the frame clockwise, transpose=2 counter-clockwise.
        return $position === 'left'
            ? "transpose=1,{$caption},transpose=2"
            : "transpose=2,{$caption},transpose=1";
    }

    return $draw($fontSize, $position === 'top'
        ? "x=(w-text_w)/2:y={$margin}"
        : "x=(w-text_w)/2:y=h-text_h-{$margin}");
}

/**
 * Turn a validated plan into an FFmpeg argv array.
 *
 * Layout of the filter graph:
 *   cover card -> clip 0 -> clip 1 -> ... -> ending card
 * chained with xfade, each segment first normalised to the same size, frame
 * rate, pixel format and SAR (xfade requires identical inputs).
 *
 * Every segment chain must END with `setpts=PTS-STARTPTS,fps=N`, in that order.
 * setpts rebases each segment's timestamps to zero (xfade needs that to place
 * the crossfades), but it also marks the stream's frame rate as unknown (1/0).
 * FFmpeg 7's xfade rejects a non-CFR input outright — "The inputs needs to be a
 * constant frame rate; current rate of 1/0 is invalid" — so the trailing fps
 * filter must come after setpts to re-declare the rate. FFmpeg 6 tolerated the
 * unknown rate, which is why this only shows up on newer servers.
 *
 * @return string[] argv
 */
function bsve_build_ffmpeg_args(array $plan, array $job, string $workDir, string $outFile): array
{
    $txtDir = $workDir . '/txt';
    if (!is_dir($txtDir)) {
        mkdir($txtDir, 0755, true);
    }

    $w = BSVE_WIDTH;
    $h = BSVE_HEIGHT;
    $fps = BSVE_FPS;
    $card = "color=c=0x0D47A1:s={$w}x{$h}:r={$fps}";

    $args = [BSVE_FFMPEG, '-y'];
    $filters = [];
    $segments = [];   // [label, duration]

    // --- Input 0: the cover card. ---
    $coverDur = $plan['cover']['duration_sec'];
    $args = array_merge($args, ['-f', 'lavfi', '-t', (string) $coverDur, '-i', $card]);

    $coverChain = ["[0:v]format=yuv420p,setsar=1"];
    // Guard: drawing an empty string yields a blank card, which reads as "the
    // cover is missing". bsve_validate_plan() should have filled this in.
    if (trim($plan['cover']['title']) !== '') {
        $coverChain[] = sprintf(
            'drawtext=fontfile=%s:textfile=%s:fontcolor=white:fontsize=64:x=(w-text_w)/2:y=(h-text_h)/2-40',
            BSVE_FONT,
            bsve_text_file($txtDir, 'cover_title', $plan['cover']['title'])
        );
    }
    if ($plan['cover']['subtitle'] !== '') {
        $coverChain[] = sprintf(
            'drawtext=fontfile=%s:textfile=%s:fontcolor=0xBBDEFB:fontsize=34:x=(w-text_w)/2:y=(h-text_h)/2+50',
            BSVE_FONT,
            bsve_text_file($txtDir, 'cover_subtitle', $plan['cover']['subtitle'])
        );
    }
    // setpts last, then fps, to hand xfade a CFR input (see the docblock).
    $coverChain[] = 'setpts=PTS-STARTPTS';
    $coverChain[] = "fps={$fps}";
    $filters[] = implode(',', $coverChain) . '[seg0]';
    $segments[] = ['seg0', $coverDur];

    // --- Inputs 1..n: the clips, in plan order. ---
    foreach ($plan['clips'] as $n => $clip) {
        $src = $job['clips'][$clip['source_index']];
        $args[] = '-i';
        $args[] = $src['path'];

        $input = $n + 1;                 // ffmpeg input index
        $label = 'seg' . ($n + 1);       // segment label

        $chain = [sprintf(
            '[%d:v]scale=%d:%d:force_original_aspect_ratio=decrease,'
            . 'pad=%d:%d:(ow-iw)/2:(oh-ih)/2,setsar=1,format=yuv420p',
            $input, $w, $h, $w, $h
        )];
        if ($clip['text'] !== '') {
            $chain[] = bsve_drawtext(
                bsve_text_file($txtDir, 'clip_' . $n, $clip['text']),
                $clip['position'],
                $clip['font_size'],
                $clip['text'],
                $h
            );
        }
        // setpts last, then fps, to hand xfade a CFR input (see the docblock).
        $chain[] = 'setpts=PTS-STARTPTS';
        $chain[] = "fps={$fps}";

        $filters[] = implode(',', $chain) . "[{$label}]";
        $segments[] = [$label, $src['duration_sec']];
    }

    // --- Input n+1: the ending card. ---
    $endInput = count($plan['clips']) + 1;
    $endDur   = $plan['ending']['duration_sec'];
    $args = array_merge($args, ['-f', 'lavfi', '-t', (string) $endDur, '-i', $card]);

    $lines = $plan['ending']['lines'];
    $endChain = ["[{$endInput}:v]format=yuv420p,setsar=1"];
    $lineHeight = 56;
    $top = (count($lines) - 1) * $lineHeight / 2;
    foreach ($lines as $i => $line) {
        // First line is the closing message, so give it more weight.
        $size = $i === 0 ? 48 : 30;
        $offset = (int) round($i * $lineHeight - $top);
        $sign = $offset < 0 ? '-' : '+';
        $endChain[] = sprintf(
            'drawtext=fontfile=%s:textfile=%s:fontcolor=white:fontsize=%d:x=(w-text_w)/2:y=(h-text_h)/2%s%d',
            BSVE_FONT,
            bsve_text_file($txtDir, 'ending_' . $i, $line),
            $size,
            $sign,
            abs($offset)
        );
    }
    // setpts last, then fps, to hand xfade a CFR input (see the docblock).
    $endChain[] = 'setpts=PTS-STARTPTS';
    $endChain[] = "fps={$fps}";
    $filters[] = implode(',', $endChain) . '[segE]';
    $segments[] = ['segE', $endDur];

    // --- Chain the segments together with xfade. ---
    // Each xfade overlaps the two inputs by `duration`, so the running length
    // grows by (next segment - transition) each time, and the next crossfade
    // starts `transition` seconds before the running end.
    $t = $plan['transition']['duration_sec'];
    $defaultStyle = $plan['transition']['style'];

    [$prevLabel, $running] = $segments[0];
    for ($i = 1; $i < count($segments); $i++) {
        [$label, $dur] = $segments[$i];
        // Segments are: cover, clip 1..N, ending. Segment $i (2..N) follows
        // plan clip $i-2, so that clip's own "transition after" applies;
        // everything else (cover, ending) uses the default style.
        $style = $defaultStyle;
        $prevClip = $plan['clips'][$i - 2] ?? null;
        // Only gaps between two clips: the last clip's gap leads to the ending card.
        if ($i >= 2 && $i <= count($plan['clips']) && $prevClip !== null
            && in_array($prevClip['transition_after'] ?? '', BSVE_TRANSITIONS, true)) {
            $style = $prevClip['transition_after'];
        }
        $offset = $running - $t;
        $outLabel = 'x' . $i;
        $filters[] = sprintf(
            '[%s][%s]xfade=transition=%s:duration=%s:offset=%s[%s]',
            $prevLabel,
            $label,
            $style,
            rtrim(rtrim(number_format($t, 3, '.', ''), '0'), '.'),
            rtrim(rtrim(number_format($offset, 3, '.', ''), '0'), '.'),
            $outLabel
        );
        $prevLabel = $outLabel;
        $running = $running + $dur - $t;
    }

    $totalDur = $running;

    // --- Sound track: loop it to cover the whole movie, then fade. ---
    $hasAudio = $job['soundtrack'] !== null;
    if ($hasAudio) {
        $audioInput = $endInput + 1;
        $args = array_merge($args, [
            '-stream_loop', '-1',
            '-i', $job['soundtrack']['path'],
        ]);

        $fadeIn  = $plan['audio']['fade_in_sec'];
        $fadeOut = min($plan['audio']['fade_out_sec'], $totalDur / 2);
        $fadeOutStart = max(0.0, $totalDur - $fadeOut);

        $filters[] = sprintf(
            '[%d:a]aformat=sample_fmts=fltp:sample_rates=44100:channel_layouts=stereo,'
            . 'atrim=0:%s,asetpts=PTS-STARTPTS,afade=t=in:st=0:d=%s,afade=t=out:st=%s:d=%s[aout]',
            $audioInput,
            number_format($totalDur, 3, '.', ''),
            number_format($fadeIn, 3, '.', ''),
            number_format($fadeOutStart, 3, '.', ''),
            number_format($fadeOut, 3, '.', '')
        );
    }

    $args = array_merge($args, [
        '-filter_complex', implode(';', $filters),
        '-map', "[{$prevLabel}]",
    ]);
    if ($hasAudio) {
        $args = array_merge($args, ['-map', '[aout]', '-c:a', 'aac', '-b:a', '192k']);
    }
    $args = array_merge($args, [
        '-c:v', 'libx264',
        '-preset', 'medium',
        '-crf', '23',
        '-pix_fmt', 'yuv420p',
        '-r', (string) $fps,
        '-movflags', '+faststart',
        $outFile,
    ]);

    return $args;
}


// ---------------------------------------------------------------------------
// Users and projects
// ---------------------------------------------------------------------------

/** Connects to the bluesky database (settings and password live outside git). */
function bsve_pdo(): PDO
{
    if (!is_readable(BSVE_DB_CONFIG)) {
        throw new RuntimeException('missing DB config ' . BSVE_DB_CONFIG);
    }
    $c = include BSVE_DB_CONFIG;
    return new PDO(
        "mysql:host={$c['host']};dbname={$c['dbname']};charset=utf8mb4",
        $c['user'],
        $c['pass'],
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
}

/**
 * Optional name columns (middle_name, suffix, name_seq) on the shared customers
 * table. They exist only after backend/customers_name_columns.sql has been run;
 * until then everything keeps working with first and last name only.
 *
 * @return array<string,true>
 */
function bsve_name_cols(PDO $pdo): array
{
    static $cols = null;
    if ($cols === null) {
        $cols = [];
        foreach ($pdo->query('SHOW COLUMNS FROM customers') as $r) {
            $cols[strtolower($r['Field'])] = true;
        }
    }
    return $cols;
}

/** "Tony D Shen, Sr., 01": first [middle] last[, suffix][, number that tells equal names apart]. */
function bsve_display_name(array $r): string
{
    $name = trim($r['first_name'] . ' ' . trim((string) ($r['middle_name'] ?? '')) . ' ' . $r['last_name']);
    $name = (string) preg_replace('/\s+/u', ' ', $name);
    $suffix = trim((string) ($r['suffix'] ?? ''));
    if ($suffix !== '') {
        $name .= ', ' . $suffix;
    }
    $seq = (int) ($r['name_seq'] ?? 0);
    if ($seq > 0) {
        $name .= ', ' . sprintf('%02d', $seq);
    }
    return $name;
}

/**
 * The number that tells a new customer from earlier ones with the very same name
 * (first, middle, last and suffix, ignoring case) in this app: null for the
 * first, then 1, 2, 3 ... shown as 01, 02, 03. Call inside the registration
 * transaction. Returns false when all 99 numbers are taken.
 *
 * @return int|null|false
 */
function bsve_next_name_seq(PDO $pdo, string $first, string $middle, string $last, string $suffix)
{
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) AS n, COALESCE(MAX(name_seq), 0) AS top FROM customers
         WHERE app_code = ? AND LOWER(first_name) = LOWER(?) AND LOWER(COALESCE(middle_name, '')) = LOWER(?)
           AND LOWER(last_name) = LOWER(?) AND LOWER(COALESCE(suffix, '')) = LOWER(?) FOR UPDATE"
    );
    $stmt->execute([BSVE_APP_CODE, $first, $middle, $last, $suffix]);
    $row = $stmt->fetch();
    if ((int) $row['n'] === 0) {
        return null;
    }
    $next = max((int) $row['top'], 0) + 1;
    return $next > 99 ? false : $next;
}

/**
 * Which apps a customer may open lives in `apps` and `app_subscriptions`
 * (backend/apps_and_subscriptions.sql). Until that file has been run the tables
 * don't exist and nothing is checked, so deploying this first is safe.
 */
function bsve_subscriptions_ready(PDO $pdo): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $pdo->query('SELECT 1 FROM app_subscriptions LIMIT 1');
            $pdo->query('SELECT 1 FROM apps LIMIT 1');
            $ready = true;
        } catch (PDOException $e) {
            // "Table doesn't exist" (1146), or "SELECT denied" (1142): the web user has no rights on a table
            // that was never created, and MySQL reports that instead. Anything else is a real error.
            if (!in_array((int) ($e->errorInfo[1] ?? 0), [1146, 1142], true)) {
                throw $e;
            }
            $ready = false;
        }
    }
    return $ready;
}

/** A new customer starts with an Active subscription to this app. No-op until the tables exist. */
function bsve_start_subscription(PDO $pdo, int $customerId, string $note = ''): void
{
    if (!bsve_subscriptions_ready($pdo)) {
        return;
    }
    $pdo->prepare(
        "INSERT IGNORE INTO app_subscriptions (customer_id, app_id, status, subscribed_at, status_changed_at, notes)
         VALUES (?, ?, 'Active', NOW(), NOW(), ?)"
    )->execute([$customerId, BSVE_APP_CODE, $note !== '' ? $note : null]);
}

/**
 * Called when the app asks to make a video: null when the customer may use the
 * app, otherwise the message to show. A customer with no subscription row (added
 * by hand, or before subscriptions existed) counts as subscribed and gets an
 * Active row.
 */
function bsve_subscription_block(PDO $pdo, int $customerId): ?string
{
    if (!bsve_subscriptions_ready($pdo)) {
        return null;
    }
    $stmt = $pdo->prepare(
        'SELECT s.status, a.app_name FROM app_subscriptions s
         LEFT JOIN apps a ON a.app_id = s.app_id WHERE s.customer_id = ? AND s.app_id = ?'
    );
    $stmt->execute([$customerId, BSVE_APP_CODE]);
    $row = $stmt->fetch();
    if (!$row) {
        bsve_start_subscription($pdo, $customerId, 'created automatically on first use');
        return null;
    }
    $app = $row['app_name'] ?: 'Blue Sky Video Editor';
    if ($row['status'] === 'Active') {
        $pdo->prepare('UPDATE app_subscriptions SET last_opened_at = NOW() WHERE customer_id = ? AND app_id = ?')
            ->execute([$customerId, BSVE_APP_CODE]);
        return null;
    }
    return $row['status'] === 'Suspended'
        ? "Your $app account is suspended. Please contact support@datacommlab.com."
        : "Your subscription to $app is no longer active. Please contact support@datacommlab.com to resubscribe.";
}

/** The user's customer record for this app, or null (email match ignores case). */
function bsve_find_customer(PDO $pdo, string $email): ?array
{
    $email = trim($email);
    if ($email === '') {
        return null;
    }
    $extra = '';
    $have = bsve_name_cols($pdo);
    foreach (['middle_name', 'suffix', 'name_seq'] as $col) {
        if (isset($have[$col])) {
            $extra .= ", $col";
        }
    }
    $stmt = $pdo->prepare(
        "SELECT id, first_name, last_name, email{$extra} FROM customers WHERE email = ? AND app_code = ? LIMIT 1"
    );
    $stmt->execute([$email, BSVE_APP_CODE]);
    return $stmt->fetch() ?: null;
}

/**
 * First_Middle_Last_Suffix_ID, e.g. Tony_D_Shen_Sr_12. Letters and digits only in
 * the names; missing middle name or suffix is simply left out. The ID already makes
 * the folder unique, so the two-digit name number is not part of it.
 */
function bsve_user_dir_name(array $customer): string
{
    $parts = [];
    foreach ([
        $customer['first_name'], $customer['middle_name'] ?? '', $customer['last_name'], $customer['suffix'] ?? '',
    ] as $name) {
        $clean = preg_replace('/[^a-zA-Z0-9]/', '', (string) $name);
        if ($clean !== '') {
            $parts[] = $clean;
        }
    }
    if (!$parts) {
        $parts[] = 'User';   // e.g. a name written only in Chinese
    }
    $parts[] = (int) $customer['id'];
    return implode('_', $parts);
}

/** Titles match ignoring case and extra spaces. */
function bsve_normalize_title(string $title): string
{
    $title = trim((string) preg_replace('/\s+/u', ' ', $title));
    return function_exists('mb_strtolower') ? mb_strtolower($title, 'UTF-8') : strtolower($title);
}

/** Folder-safe name for a project title. */
function bsve_title_slug(string $title): string
{
    $slug = preg_replace('/[^a-z0-9]+/i', '-', $title);
    return trim(strtolower((string) $slug), '-') ?: 'blue-sky-video';
}

/**
 * Finds or creates the user's project for this title. A title that matches
 * one of the user's projects (ignoring case and spacing) is an UPDATE: it
 * reuses the same folder, so the video's link stays the same. Any other title
 * is a new project with a new folder.
 *
 * The list lives in the private work dir, under an exclusive lock so two
 * uploads cannot claim the same folder.
 *
 * @return array{folder:string,is_update:bool}
 */
function bsve_claim_project(string $userDir, string $title): array
{
    $dir = BSVE_WORK_DIR . 'users/' . $userDir;
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new RuntimeException("Could not create $dir");
    }
    $lock = fopen($dir . '/.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Could not lock the projects list');
    }
    try {
        $file = $dir . '/projects.json';
        $index = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
        if (!is_array($index)) {
            $index = [];
        }

        $key = bsve_normalize_title($title);
        $now = date('c');
        if (isset($index[$key])) {
            $index[$key]['updated'] = $now;
            $result = ['folder' => $index[$key]['folder'], 'is_update' => true];
        } else {
            $taken = array_map(static fn ($p) => strtolower($p['folder']), $index);
            $slug = bsve_title_slug($title);
            $folder = $slug;
            for ($n = 2; in_array(strtolower($folder), $taken, true); $n++) {
                $folder = $slug . '-' . $n;
            }
            $index[$key] = ['title' => $title, 'folder' => $folder, 'created' => $now, 'updated' => $now];
            $result = ['folder' => $folder, 'is_update' => false];
        }
        file_put_contents($file, json_encode($index, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $result;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** Base file name (no extension) of a job's finished video: its project folder. */
function bsve_video_slug(array $job): string
{
    return $job['project_folder'] ?? bsve_title_slug($job['project_title'] ?: 'blue-sky-video');
}

/** The public folder (filesystem path) the finished video is published into. */
function bsve_pub_dir(array $job): string
{
    return BSVE_PUB_DIR . ($job['user_dir'] ?? $job['job_id']) . '/' . bsve_video_slug($job);
}

/** The public URL the finished video will have. Known before rendering starts. */
function bsve_video_url(array $job): string
{
    return BSVE_PUB_URL . ($job['user_dir'] ?? $job['job_id']) . '/'
        . rawurlencode(bsve_video_slug($job)) . '/' . rawurlencode(bsve_video_slug($job) . '.mp4');
}

/** Writes job.json (the job's private record). */
function bsve_save(array $job): void
{
    file_put_contents(
        BSVE_WORK_DIR . $job['job_id'] . '/job.json',
        json_encode($job, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
}
