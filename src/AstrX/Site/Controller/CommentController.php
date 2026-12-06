<?php
declare(strict_types=1);

namespace AstrX\Site\Controller;

use AstrX\Auth\Gate;
use AstrX\Captcha\CaptchaService;
use AstrX\Comment\CommentService;
use AstrX\Csrf\CsrfHandler;
use AstrX\Http\Request;
use AstrX\Http\Response;
use AstrX\I18n\LangCatalog;
use AstrX\I18n\Translator;
use AstrX\Page\Page;
use AstrX\User\Ban\BannedDiagnostic;
use AstrX\User\Ban\SiteBans;
use AstrX\Result\DiagnosticsCollector;
use AstrX\Result\Result;
use AstrX\Routing\CurrentUrl;
use AstrX\Routing\UrlGenerator;
use AstrX\Comment\CommentPrgHandler;
use AstrX\Session\FlashBag;
use AstrX\Comment\CommentState;
use AstrX\Template\ContextScope;
use AstrX\Site\DefaultTemplateContext;
use AstrX\User\AvatarService;
use AstrX\User\UserSession;
use AstrX\Kernel\AbstractController;
use AstrX\Comment\CommentPermission;

/**
 * Shows a page's comments and takes new ones. ContentManager adds it after
 * the page's own controller when page.comments=1.
 *
 * - It uses CommentPrgHandler (its own session namespace and `_cp` query key)
 *   rather than the shared PrgHandler, so another controller on the page
 *   cannot consume the comment's PRG token first.
 * - Comment paging has its own query parameters (cp/co/cs/ci), separate from
 *   the news ones (pn/show/order), and its links keep every other parameter.
 * - Nesting: assembleTree() returns a depth-first flat list, and each row
 *   carries close_divs_html with the right number of </div> tags. The
 *   template opens one outer div per comment and never closes it itself, so
 *   replies render inside their parent.
 * - Conditional sections use [$enriched], never a bool, so the template
 *   engine keeps the comment row's context inside them.
 * - A page can give each thing it shows a thread of its own (the blog: one
 *   per post): its controller sets the request attribute `comment_item` to
 *   the thing's id, or `comments_off` when what it shows takes no comments.
 *   Such a thread is shown whole, on the address the reader is on.
 */
final class CommentController extends AbstractController
{
    private const FORM = 'comment';

    /** Comment-specific query param names — must never collide with news params. */
    private const CP_PAGE   = 'cp'; // comment page number
    private const CP_ORDER  = 'co'; // 'asc' | 'desc'
    private const CP_SHOW   = 'cs'; // per page (int, 0=all)
    private const CP_INDENT = 'ci'; // 1=nest | 0=flat

    /** Default comment settings */
    private const DEFAULT_ORDER  = 'asc';
    private const DEFAULT_INDENT = 1;

    public function __construct(
        DiagnosticsCollector                   $collector,
        private readonly DefaultTemplateContext $ctx,
        private readonly Request               $request,
        private readonly Page                  $page,
        private readonly CommentService        $commentService,
        private readonly Gate                  $gate,
        private readonly UserSession           $session,
        private readonly CsrfHandler           $csrf,
        private readonly CommentPrgHandler     $commentPrg,
        private readonly UrlGenerator          $urlGen,
        private readonly Translator            $t,
        private readonly AvatarService         $avatarService,
        private readonly CaptchaService        $captchaService,
        private readonly FlashBag              $flash,
        private readonly LangCatalog           $catalog,
        private readonly SiteBans              $bans,
        private readonly CurrentUrl            $currentUrl,
    ) {
        parent::__construct($collector);
    }

    // =========================================================================

    public function handle(): Result
    {
        if ($this->request->attributes()->get('comments_off') === true) {
            return $this->ok();
        }
        // Comment submissions use _cp query key (CommentPrgHandler)
        $cpToken = $this->request->query()->get(CommentPrgHandler::QUERY_KEY);
        if (is_string($cpToken) && $cpToken !== '') {
            $this->processSubmission($cpToken);
            Response::redirect($this->pageBaseUrl())
                ->send()->drainTo($this->collector);
            exit;
        }

        $this->renderComments();
        return $this->ok();
    }

    // =========================================================================
    // Form submission
    // =========================================================================

    private function processSubmission(string $cpToken): void
    {
        $posted     = $this->commentPrg->pull($cpToken) ?? [];
        $csrfResult = $this->csrf->verify(self::FORM, self::mStr($posted, '_csrf', ''));
        if (!$csrfResult->isOk()) {
            $csrfResult->drainTo($this->collector);
            $this->flash->set('error', $this->t->t('comment.error.csrf'));
            return;
        }

        $action = self::mStr($posted, 'action', 'post');

        // Anyone with comment.flag may report a comment to the moderators.
        if ($action === 'flag') {
            $flagged = $this->commentService->flag(self::mInt($posted, 'id', 0))->drainTo($this->collector);
            if ($flagged->isOk()) {
                $this->flash->set('success', $this->t->t('comment.flagged'));
            }
            return;
        }

        // Admin quick-moderation
        if (in_array($action, ['hide', 'unhide', 'delete'], true)) {
            if ($this->gate->can(CommentPermission::ADMIN)) {
                $id = self::mInt($posted, 'id', 0);
                if ($id > 0) {
                    match ($action) {
                        'hide'   => $this->commentService->hide($id)->drainTo($this->collector),
                        'unhide' => $this->commentService->unhide($id)->drainTo($this->collector),
                        'delete' => $this->commentService->delete($id)->drainTo($this->collector),
                    };
                }
            }
            return;
        }

        // Captcha for guests
        if (!$this->session->isLoggedIn()) {
            $captchaResult = $this->captchaService->verify(
                self::mStr($posted, 'captcha_id', ''),
                self::mStr($posted, 'captcha_text', '')
            );
            if (!$captchaResult->isOk()) {
                $captchaResult->drainTo($this->collector);
                return;
            }
        }

        $content  = self::mStr($posted, 'content', '');
        $name     = ($posted['name']  ?? '') !== '' ? (is_scalar($posted['name']) ? (string)$posted['name'] : '')  : null;
        $email    = ($posted['email'] ?? '') !== '' ? (is_scalar($posted['email']) ? (string)$posted['email'] : '') : null;
        // reply_to arrives from the PRG store, which mirrors $_POST — every value
        // there is a STRING (e.g. "5"), never a PHP int. The previous guard used
        // is_int() and so always fell through to 0, meaning findById(0) failed with
        // reply_not_found and NO reply ever linked to its parent. Parse the numeric
        // string to an int and treat <= 0 (and the empty top-level value) as null.
        $replyToRaw = $posted['reply_to'] ?? null;
        $replyToInt = is_numeric($replyToRaw) ? (int) $replyToRaw : 0;
        $replyTo    = $replyToInt > 0 ? $replyToInt : null;
        $remoteIp   = $this->request->ip();

        $postResult = $this->commentService->post(
            $this->page->id, $content, $name, $email, $replyTo, $remoteIp, $this->item()
        );

        if ($postResult->isOk()) {
            $postResult->drainTo($this->collector);
            $this->flash->set('success', $this->t->t('comment.posted'));
            return;
        }

        // The flash below tells the poster why the comment was refused, in the
        // words the site chose (an antispam rule's own message, say). The
        // refusal's own diagnostic would say the same thing twice; anything
        // else, a database error say, still goes to the message bar.
        $this->collector->emitAll($postResult->diagnostics()->filter(
            static fn (\AstrX\Result\DiagnosticInterface $d): bool => !str_starts_with($d->id(), 'astrx.comment/')
                || $d->id() === 'astrx.comment/db_error',
        ));

        // A ban in force says so itself (a diagnostic, kept across the redirect).
        $errRaw = $postResult->error();
        $banned = $postResult->diagnostics()->filter(static fn ($d): bool => $d instanceof BannedDiagnostic)->count() > 0;
        if ($banned && (!is_string($errRaw) || $errRaw === '')) {
            return;
        }
        $key    = is_string($errRaw) && $errRaw !== '' ? $errRaw : 'comment.error.generic';
        // Resolve the key; if it belongs to a domain not loaded on this page
        // (e.g. a custom antispam message key picked from another catalog), load
        // every top-level domain and retry so it still resolves.
        $msg = $this->t->t($key, fallback: '');
        if ($msg === '') {
            foreach ($this->catalog->domains() as $domain) {
                $this->t->load($domain);
            }
            $msg = $this->t->t($key, fallback: $key);
        }
        $this->flash->set('error', $msg);
    }

    // =========================================================================
    // Rendering
    // =========================================================================

    private function renderComments(): void
    {
        // ── Read comment display parameters from query string ─────────────────
        $pageNumRaw = $this->request->query()->get(self::CP_PAGE) ?? 1;
        $pageNum    = max(1, is_int($pageNumRaw) ? $pageNumRaw : (is_numeric($pageNumRaw) ? (int)$pageNumRaw : 1));
        $orderRaw   = $this->request->query()->get(self::CP_ORDER);
        $order      = is_string($orderRaw) ? $orderRaw : self::DEFAULT_ORDER;
        $descending = ($order === 'desc');
        $perPage    = $this->commentService->commentsPerPage();
        // A REQUEST-supplied count is clamped to [1,200] — a public
        // ?cs=0 must NOT force an unpaged full-page comment load (onion-bandwidth
        // amplification). Only the admin default ($perPage) may be 0 (= show all),
        // matching Pagination::fromRequest's MAX_REQUEST_PER_PAGE cap.
        $csPerPage  = ($this->request->query()->get(self::CP_SHOW) !== null)
            ? max(1, min(200, (is_numeric($csShowRaw2 = $this->request->query()->get(self::CP_SHOW)) ? (int)$csShowRaw2 : 1)))
            : $perPage;
        $indent     = ($this->request->query()->get(self::CP_INDENT) !== null)
            ? (is_numeric($indRaw = $this->request->query()->get(self::CP_INDENT)) ? (int)$indRaw : self::DEFAULT_INDENT)
            : self::DEFAULT_INDENT;
        $nested     = ($indent !== 0);

        // Bare page URL — used for form actions, PRG target, cancel-reply link.
        $pageBase = $this->pageBaseUrl();

        // ── Fetch comments ────────────────────────────────────────────────────
        // $csPerPage = 0 means 'show all' (no limit), just like news does.
        // We pass it explicitly to getCommentsForPage so the offset/limit are correct.
        // A thread of its own (a blog post's) is shown whole.
        $item = $this->item();
        if ($item !== null) {
            $pageNum   = 1;
            $csPerPage = 200;
        }
        $countResult = $this->commentService->countForPage($this->page->id, $item);
        $countResult->drainTo($this->collector);
        $total = $countResult->isOk() ? $countResult->unwrap() : 0;

        $effectivePerPage = $csPerPage > 0 ? $csPerPage : $perPage;
        $pageCount = $effectivePerPage > 0 ? max(1, (int) ceil($total / $effectivePerPage)) : 1;
        // Clamp pageNum after we know how many pages exist
        $pageNum = min($pageNum, max(1, $pageCount));

        $commentsResult = $this->commentService->getCommentsForPage(
                     $this->page->id, $pageNum, $descending,
            itemId: $item,
            perPage: $csPerPage > 0 ? $csPerPage : null,
        );
        $commentsResult->drainTo($this->collector);
        $flat = $commentsResult->isOk() ? $commentsResult->unwrap() : [];

        // When flat mode: zero out depths so close_divs_html is always '</div>'
        if (!$nested) {
            foreach ($flat as &$row) { $row['depth'] = 0; }
            unset($row);
        }

        // URL building is deferred to DefaultTemplateContext::finalise().
        // CommentController only registers the current state; finalise() generates
        // all pagination URLs once both SubPageState and CommentState are known.

        $resolvedPageUrlId = $this->page->i18n
            ? $this->t->t($this->page->urlId, fallback: $this->page->urlId)
            : $this->page->urlId;

        $isAdmin       = $this->gate->can(CommentPermission::ADMIN);
        // Who may comment (and so reply): not a banned address, which reads why.
        $banNotice = '';
        $ban = $this->bans->forAddress($this->request->ip())->drainTo($this->collector)->valueOr(null);
        if ($ban instanceof \AstrX\User\Ban\Ban) {
            $banNotice = $ban->message($this->t);
        }
        $canPost       = $banNotice === '' && $this->gate->can(CommentPermission::POST);
        $canFlag       = $this->gate->can(CommentPermission::FLAG);
        $allowReplies  = $canPost && $this->commentService->allowReplies();
        $useIdenticons = $this->avatarService->useIdenticons();
        $profileSlug   = $this->t->t('WORDING_PROFILE', fallback: 'WORDING_PROFILE');
        $reportSlug    = $this->t->t('WORDING_REPORT', fallback: 'WORDING_REPORT');

        // Build reply_to pre-fill URL (strips reply_to, keeps other params)
        $replyToPreFill  = (is_numeric($vq_reply_to = $this->request->query()->get('reply_to')) ? (int)$vq_reply_to : 0);
        $cancelReplyUrl  = $pageBase;

        // Translatable display fallback for anonymous authors (stored as NULL in
        // the DB by CommentService). Resolved once; the loop reuses it per row.
        $anonymousName = $this->t->t('comment.anonymous', fallback: 'Anonymous');

        $comments = [];
        foreach ($flat as $i => $row) {
            $isHidden = self::mBool($row, 'hidden');
            $replyTo  = isset($row['reply_to']) && (is_int($row['reply_to']) ? $row['reply_to'] : 0) > 0
                ? (is_int($row['reply_to']) ? $row['reply_to'] : 0) : null;

            if ($row['user_id'] !== null) {
                $dnRaw = $row['user_display_name'] ?? $row['name'] ?? $anonymousName;
                $displayName = is_scalar($dnRaw) ? (string)$dnRaw : $anonymousName;
                $avatarSrc   = $this->urlGen->toPagePath('avatar', [is_scalar($row['user_id']) ? (string)$row['user_id'] : '']);
                $profileUrl  = $this->urlGen->toPagePath($profileSlug, [], ['uid' => is_scalar($row['user_id']) ? (string)$row['user_id'] : ''], pathParams: true);
            } else {
                $displayName = ($row['name'] ?? '') !== '' ? (is_scalar($row['name']) ? (string)$row['name'] : '') : $anonymousName;
                $profileUrl  = '';
                $avatarSrc   = $useIdenticons
                    ? $this->urlGen->toPagePath('avatar', [], [
                        'seed' => hash('sha256', is_scalar($row['name'] ?? null) ? (string)$row['name'] : ''),
                    ], pathParams: true)
                    : '';
            }

            $enriched = $row + [
                    'display_name' => $displayName,
                    'avatar_src'   => $avatarSrc,
                    'profile_url'  => $profileUrl,
                    'row_class'    => $isHidden ? ' dimmed' : '',
                    'is_own'       => $this->session->isLoggedIn()
                                      && $row['user_id'] === $this->session->userId(),
                ];

            // $row carries every DB column, including a guest
            // commenter's self-submitted `email` (PII / deanonymization) and the
            // internal `flagged`/`hidden` moderation state. This item is published
            // to the API via ContextScope::SHARED, so on a page that is BOTH
            // api_enabled and comments-enabled (the seeded front page is both) an
            // UNAUTHENTICATED API caller would receive them. The HTML template
            // renders none of these — strip them so the API projection can never
            // expose more than the web view. ($isHidden was already captured.)
            unset($enriched['email'], $enriched['flagged'], $enriched['hidden']);

            // reply_url MUST be set before the section wrappers below.
            // The snapshot [$enriched] is taken by value — any key added after
            // reply_section is assigned will NOT appear inside {{#reply_section}}.
            $enriched['reply_url'] = $pageBase . (str_contains($pageBase, '?') ? '&' : '?') . 'reply_to=' . (is_int($row['id']) ? $row['id'] : 0) . '#comment_form';
            $enriched['report_url'] = $this->urlGen->toPage($reportSlug, [
                'type' => 'comment', 'id' => self::mInt($row, 'id', 0), 'back' => $pageBase,
            ]);

            // ── Section wrappers ──────────────────────────────────────────────
            // RULE: no section that reads row fields may be nested inside another.
            // Every conditional is a separate top-level key → [$enriched] or false.
            $hasAvatar  = ($avatarSrc !== '');
            $hasProfile = ($profileUrl !== '');
            $enriched['avatar_profile_section'] = ($hasAvatar && $hasProfile)  ? [$enriched] : false;
            $enriched['avatar_plain_section']   = ($hasAvatar && !$hasProfile) ? [$enriched] : false;
            $enriched['name_profile_section']   = $hasProfile                  ? [$enriched] : false;
            $enriched['name_plain_section']      = !$hasProfile                ? [$enriched] : false;
            $enriched['reply_to_section']        = ($replyTo !== null)          ? [$enriched] : false;
            $enriched['reply_section']           = $allowReplies                ? [$enriched] : false;
            $enriched['admin_hide_section']      = ($isAdmin && !$isHidden)    ? [$enriched] : false;
            $enriched['admin_unhide_section']    = ($isAdmin && $isHidden)     ? [$enriched] : false;
            $enriched['admin_delete_section']    = $isAdmin                    ? [$enriched] : false;
            // Report it to the moderators, unless it is your own. Members get
            // the report form (Admin > Reports, with a reason); guests the
            // one-click flag (Admin > Comments, "flagged"). Shown whether or
            // not someone already did, which would otherwise leak the
            // moderation state.
            $ownComment = $this->session->isLoggedIn() && self::mStr($row, 'user_id', '') === $this->session->userId();
            $member = $this->session->isLoggedIn();
            $enriched['flag_section']   = ($canFlag && !$member && !$ownComment) ? [$enriched] : false;
            $enriched['report_section'] = ($member && !$ownComment) ? [$enriched] : false;

            // close_divs_html: closes outer comment div(s) to produce nesting
            $d  = self::mInt($row, 'depth', 0);
            if (isset($flat[$i + 1])) {
                /** @var array<string,mixed> $nextItem */
                $nextItem = $flat[$i + 1];
                $nd = is_int($nextItem['depth'] ?? null) ? $nextItem['depth'] : 0;
            } else { $nd = -1; }
            if ($nd > $d)       { $close = 0; }
            elseif ($nd === $d) { $close = 1; }
            elseif ($nd >= 0)   { $close = $d - $nd + 1; }
            else                { $close = $d + 1; }
            $enriched['close_divs_html'] = str_repeat('</div>', $close);

            $comments[] = $enriched;
        }

        // ── Register comment state ────────────────────────────────────────────
        // finalise() generates all comment pagination URLs from this (not for
        // a thread of its own: shown whole, it has no pages).
        if ($item === null) {
            $this->ctx->setCommentState(new CommentState(
                                            resolvedPageUrlId: $resolvedPageUrlId,
                                            page:              $pageNum,
                                            order:             $order,
                                            perPage:           $csPerPage,
                                            indent:            $indent,
                                            defaultPerPage:    $perPage,
                                            pageCount:         $pageCount,
                                            pageWindow:        3,
                                        ));
        }

        // ── PRG setup ─────────────────────────────────────────────────────────
        $csrfToken = $this->csrf->generate(self::FORM);
        $prgId     = $this->commentPrg->createId($pageBase);

        // Captcha for guests
        $showCaptcha  = false;
        $captchaId    = '';
        $captchaImage = '';
        if (!$this->session->isLoggedIn()) {
            // At the difficulty set for comments in Admin → Captcha.
            $captchaGen = $this->captchaService->generateFor('comment')->drainTo($this->collector);
            if ($captchaGen->isOk()) {
                ['id' => $captchaId, 'image_b64' => $captchaImage] = $captchaGen->unwrap();
                $showCaptcha = true;
            }
        }

        // ── Pass vars to template ─────────────────────────────────────────────

        // Current filter state for form defaults
        $this->ctx->set('comments_order_asc',    !$descending, ContextScope::SHARED);
        $this->ctx->set('comments_order_desc',   $descending,  ContextScope::SHARED);
        $this->ctx->set('comments_indent_on',    $nested,      ContextScope::SHARED);
        $this->ctx->set('comments_indent_off',   !$nested,     ContextScope::SHARED);
        $this->ctx->set('comments_per_page_val', $csPerPage,   ContextScope::SHARED);

        // Pagination URLs generated by DefaultTemplateContext::finalise()
        $this->ctx->set('comments_any',   $comments !== [], ContextScope::SHARED);
        $this->ctx->set('comments',       $comments,        ContextScope::SHARED);
        $this->ctx->set('comments_count', $total,           ContextScope::SHARED);


        // Reply pre-fill
        $this->ctx->set('comments_reply_to',     $replyToPreFill > 0 ? $replyToPreFill : '');
        $this->ctx->set('comments_cancel_reply_url', $cancelReplyUrl . '#comment_form');

        // Form: offered to whoever may comment. A banned visitor reads why instead.
        $this->ctx->set('comments_can_post',     $canPost);
        $this->ctx->set('comments_ban_notice',   $banNotice);
        $this->ctx->set('comments_csrf',         $csrfToken);
        $this->ctx->set('comments_prg_id',       $prgId);
        $this->ctx->set('comments_logged_in',    $this->session->isLoggedIn(), ContextScope::SHARED);
        $this->ctx->set('show_captcha',          $showCaptcha);
        $this->ctx->set('captcha_id',            $captchaId);
        // Iframe-reloadable captcha — see LoginController.
        $captchaFrameUrl = $captchaId !== ''
            ? $this->urlGen->toPage($this->t->t('WORDING_CAPTCHA_FRAME'), ['cid' => $captchaId])
            : '';
        $this->ctx->set('captcha_frame_url', $captchaFrameUrl);
        // Reload button (iframe) is opt-in; off = a plain single-image captcha.
        $this->ctx->set('has_captcha_frame', $captchaFrameUrl !== '' && $this->captchaService->reloadEnabled());
        // Label used by the parent-side reload link (external to the iframe
        // so it can't be clipped by overflow:hidden — fix113).
        // Captcha translation domain holds 'captcha.reload'. Without
        // this loadDomain call, t() emits a Missing-translation diagnostic
        // (the fallback still displays correctly, just noise in logs).
        $this->t->load('Captcha');
        $this->ctx->set('captcha_reload_label', $this->t->t('captcha.reload', fallback: 'New captcha'));
        $this->ctx->set('captcha_image',         $captchaImage);

        // Labels
        $this->ctx->set('comments_heading',           $this->t->t('comment.heading'));
        $this->ctx->set('comments_none',              $this->t->t('comment.none'));
        $this->ctx->set('comments_submit_heading',    $this->t->t('comment.submit_heading'));
        $this->ctx->set('comment_label_show',         $this->t->t('comment.label.show'));
        $this->ctx->set('comment_label_order',        $this->t->t('comment.label.order'));
        $this->ctx->set('comment_label_order_asc',    $this->t->t('comment.label.order_asc'));
        $this->ctx->set('comment_label_order_desc',   $this->t->t('comment.label.order_desc'));
        $this->ctx->set('comment_label_indent',       $this->t->t('comment.label.indent'));
        $this->ctx->set('comment_label_indent_nest',  $this->t->t('comment.label.indent_nest'));
        $this->ctx->set('comment_label_indent_flat',  $this->t->t('comment.label.indent_flat'));
        $this->ctx->set('comment_label_name',         $this->t->t('comment.label.name'));
        $this->ctx->set('comment_label_email',        $this->t->t('comment.label.email'));
        $this->ctx->set('comment_label_content',      $this->t->t('comment.label.content'));
        $this->ctx->set('comment_label_reply',        $this->t->t('comment.label.reply'));
        $this->ctx->set('comment_label_captcha',      $this->t->t('comment.label.captcha'));
        // The shared captcha partial labels its answer box with captcha_label.
        $this->ctx->set('captcha_label',              $this->t->t('comment.label.captcha'));
        $this->ctx->set('comment_btn_submit',         $this->t->t('comment.btn.submit'));
        $this->ctx->set('comment_btn_filter',         $this->t->t('comment.btn.filter'));
        $this->ctx->set('comment_btn_reply',          $this->t->t('comment.btn.reply'));
        $this->ctx->set('comment_btn_cancel_reply',   $this->t->t('comment.btn.cancel_reply'));
        $this->ctx->set('comment_btn_hide',           $this->t->t('comment.btn.hide'));
        $this->ctx->set('comment_btn_flag',           $this->t->t('comment.btn.flag'));
        $this->ctx->set('comment_btn_report',         $this->t->t('comment.btn.report'));
        $this->ctx->set('comment_btn_unhide',         $this->t->t('comment.btn.unhide'));
        $this->ctx->set('comment_btn_delete',         $this->t->t('comment.btn.delete'));
        $this->ctx->set('comment_word_older',         $this->t->t('comment.word.older'));
        $this->ctx->set('comment_word_first',         $this->t->t('comment.word.first'));
        $this->ctx->set('comment_word_last',          $this->t->t('comment.word.last'));
        $this->ctx->set('comment_word_prev',          $this->t->t('comment.word.prev'));
        $this->ctx->set('comment_word_next',          $this->t->t('comment.word.next'));
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /** Translated bare page URL (no query params). */
    private function pageBaseUrl(): string
    {
        $slug = $this->t->t($this->page->urlId, fallback: $this->page->urlId);
        // A thread of its own lives at the address of its thing (/blog/<slug>).
        return $this->item() !== null && $this->currentUrl->tail() !== []
            ? $this->urlGen->toPagePath($slug, $this->currentUrl->tail())
            : $this->urlGen->toPage($slug);
    }

    /** The thing whose thread this is (request attribute comment_item), or null. */
    private function item(): ?int
    {
        $v = $this->request->attributes()->get('comment_item');
        return is_int($v) && $v > 0 ? $v : null;
    }


}
