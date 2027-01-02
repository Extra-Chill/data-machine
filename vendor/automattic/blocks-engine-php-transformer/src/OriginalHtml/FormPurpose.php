<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\OriginalHtml;

/**
 * What a form of the source is there for.
 *
 * WordPress can receive a form that sends the site's owner something. Taking over
 * any other form stops the design's own script from hearing it, so a basket or a
 * calculator would break. That is worse than a message not stored: a form counts
 * as a message only when its HTML or script shows that it is one. What its words
 * say is not looked at, so this is the same in every language.
 */
final class FormPurpose
{
    public const SENT = 'sent';
    /** Plainly something else, by its HTML alone. */
    public const OTHER = 'other';
    /** It asks for a password, a card or a sign-in. */
    public const PRIVATE = 'private';
    /** Its script passes it on to another address. */
    public const OWN_SCRIPT = 'own_script';
    /** Its script keeps what is written in the browser. */
    public const KEPT_IN_BROWSER = 'kept_in_browser';
    public const UPLOAD = 'upload';
    /** Visitors answer something in it that no browser sends, or that its script only puts in when it is sent. */
    public const FIELD_NOT_RECEIVED = 'field_not_received';
    public const UNCLEAR = 'unclear';
    /** It asks for an answer, but no button in it sends it: only a script hears the press. */
    public const NO_SEND_BUTTON = 'no_send_button';

    /** A card's number or code, in a field that does not say so with `autocomplete`: by the name its script knows it by, or by an example of the shape of a card's number. The host checks the same. */
    private const CARD_NAME = '~(?:^|[^a-z])(?:cvc|cvv|csc)2?(?![a-z])|(?:card|(?:^|[^a-z])cc)[^a-z]*(?:num|no(?![a-z])|exp|cvc|cvv|csc)~i';
    private const CARD_EXAMPLE = '~^\W*(?:[\dx•*#]{4}[ -]?){3}[\dx•*#]{4}\W*$~iu';

    /** @param string $scripts Every script of the page, its own and the files it loads. */
    public function __construct(private readonly string $scripts)
    {
    }

    /** @return array{purpose:string,reply:bool} Whether WordPress is to receive the form, and whether it asks how to answer. */
    public function of(SourceNode $form): array
    {
        $method = strtolower($form->attribute('method') ?? '');
        $action = Whitespace::trim($form->attribute('action') ?? '');
        $other = array('purpose' => self::OTHER, 'reply' => false);
        if (in_array($method, array('dialog', 'get'), true) || 'search' === $form->attribute('role') || self::isAway($action)) return $other;
        $fields = $types = array();
        $hasButton = $hasText = $named = $reply = $private = false;
        foreach ($form->findAll(static fn(SourceNode $node): bool => in_array($node->tag, array('input', 'select', 'textarea', 'button'), true)) as $node) {
            $type = 'input' === $node->tag || 'button' === $node->tag ? strtolower($node->attribute('type') ?? ('button' === $node->tag ? 'submit' : 'text')) : $node->tag;
            $types[$type] = true;
            if (in_array($type, array('submit', 'image'), true)) $hasButton = true;
            if (self::isAway(Whitespace::trim($node->attribute('formaction') ?? ''))) return $other;
            if (self::isPrivate($node)) $private = true;
            if ('button' === $node->tag || in_array($type, array('submit', 'image', 'hidden', 'button', 'reset', 'search'), true) || null !== $node->attribute('readonly')) continue;
            $name = $node->attribute('name') ?? $node->attribute('id') ?? '';
            // The theme names a field that has no name, so that it is sent.
            $fields['' === $name ? '#' . count($fields) : $name] = true;
            if ('textarea' === $type) $hasText = true;
            if (self::asksReply($node)) $reply = true;
            if (preg_match('~(?:^|\s)(?:name|given-name|family-name)(?:\s|$)~i', (string) $node->attribute('autocomplete'))) $named = true;
        }
        $isMessage = $reply || ($named && $hasText);
        if (!$hasButton) return isset($types['button']) && $isMessage && !$private ? array('purpose' => self::NO_SEND_BUTTON, 'reply' => $reply) : $other;
        if ($private) return array('purpose' => self::PRIVATE, 'reply' => $reply);
        if (count($fields) < 2 && !isset($types['email'])) return $other;
        $handlers = $this->handlers($form);
        $isMessage = $isMessage || 0 === stripos($action, 'mailto:') || str_contains($handlers, 'mailto:');

        return array('reply' => $reply, 'purpose' => match (true) {
            1 === preg_match('~https?://|[\'"`]//[\w-]+\.|\bsendBeacon\b~', $handlers) => self::OWN_SCRIPT,
            1 === preg_match('~\b(?:localStorage|sessionStorage|indexedDB)\b~', $handlers) => self::KEPT_IN_BROWSER,
            isset($types['file']) => self::UPLOAD,
            self::hasOtherFields($form) || self::fillsIn($handlers, $form) => self::FIELD_NOT_RECEIVED,
            !$isMessage => self::UNCLEAR,
            default => self::SENT,
        });
    }

    /** Whether a field asks how to answer. What browsers fill in there for the visitor says what it is, in any language. */
    private static function asksReply(SourceNode $field): bool
    {
        return ('input' === $field->tag && in_array(strtolower((string) $field->attribute('type')), array('email', 'tel'), true))
            || 1 === preg_match('~(?:^|\s)(?:email|tel|tel-national)(?:\s|$)~i', (string) $field->attribute('autocomplete'));
    }

    /** Whether a field asks for a password, a card or a sign-in. */
    private static function isPrivate(SourceNode $field): bool
    {
        return 'password' === strtolower((string) $field->attribute('type'))
            || 1 === preg_match('~(?:^|\s)(?:cc-[a-z-]+|username|current-password|new-password|one-time-code)(?:\s|$)~i', (string) $field->attribute('autocomplete'))
            || 1 === preg_match(self::CARD_NAME, $field->attribute('name') . ' ' . $field->attribute('id'))
            || 1 === preg_match(self::CARD_EXAMPLE, (string) $field->attribute('placeholder'));
    }

    /**
     * Parts of a page that ask for an email address or a phone number and have a button, but are in no form.
     *
     * @return list<SourceNode>
     */
    public static function withoutForm(SourceNode $body): array
    {
        $found = array();
        foreach ($body->findAll(static fn(SourceNode $node): bool => in_array($node->tag, array('input', 'select', 'textarea'), true) && self::asksReply($node) && null === $node->attribute('readonly') && null === $node->attribute('form')) as $field) {
            $part = null;
            for ($up = $field->parent; null !== $up && !in_array($up->tag, array('main', 'body'), true); $up = $up->parent) {
                if ('form' === $up->tag) continue 2;
                if (null === $part && null !== $up->find(static fn(SourceNode $node): bool => 'button' === $node->tag || ('input' === $node->tag && in_array(strtolower((string) $node->attribute('type')), array('button', 'submit'), true)))) $part = $up;
            }
            if (null !== $part && null === $part->find(self::isPrivate(...))) $found[spl_object_id($part)] = $part;
        }

        return array_values($found);
    }

    /** Whether an address is that of another service. */
    private static function isAway(string $address): bool
    {
        return 1 === preg_match('~^(?!mailto:)(?:[a-z][a-z0-9+.-]*:|//)~i', $address);
    }

    /**
     * Whether the script may put an answer in the form at the moment it is sent. WordPress takes the form before that.
     *
     * It makes a field then, or it gives something a value and the form has a field visitors cannot fill in themselves.
     */
    private static function fillsIn(string $handlers, SourceNode $form): bool
    {
        if (preg_match('~\bcreateElement\(\s*[\'"`](?:input|textarea)\b~', $handlers)) return true;

        return 1 === preg_match('~\.value\s*(?:[+|?&]{1,2})?=(?!=)\s*+(?!([\'"`])\1|null\b)|\.val\(\s*+(?!\)|([\'"`])\2)|\bsetAttribute\(\s*[\'"`]value\b~', $handlers)
            && null !== $form->find(static fn(SourceNode $node): bool => in_array($node->tag, array('input', 'textarea'), true) && '' !== $node->attribute('name') . $node->attribute('id')
                && ('hidden' === strtolower((string) $node->attribute('type')) || null !== $node->attribute('hidden') || null !== $node->attribute('readonly')));
    }

    /** Whether visitors fill in something that is no field to the browser, or stands outside the form. */
    private static function hasOtherFields(SourceNode $form): bool
    {
        if (null !== $form->find(static fn(SourceNode $node): bool => !in_array($node->tag, array('input', 'select', 'textarea', 'option'), true) && (
            !in_array(strtolower($node->attribute('contenteditable') ?? 'false'), array('false', 'inherit'), true)
            || null !== $node->attribute('aria-pressed')
            || in_array(strtolower($node->attribute('role') ?? ''), array('textbox', 'searchbox', 'combobox', 'listbox', 'radio', 'checkbox', 'switch', 'slider', 'spinbutton'), true)
            || (str_contains((string) $node->tag, '-') && null !== $node->attribute('name'))
        ))) return true;
        $id = $form->attribute('id') ?? '';
        if ('' === $id) return false;
        for ($root = $form; null !== $root->parent; $root = $root->parent);

        return null !== $root->find(static fn(SourceNode $node): bool => in_array($node->tag, array('input', 'select', 'textarea'), true) && $id === $node->attribute('form') && !self::holds($form, $node));
    }

    /** Whether the design sends the form to a server of its own, which does not come with its files. */
    public function expectsServer(SourceNode $form): bool
    {
        $action = Whitespace::trim($form->attribute('action') ?? '');

        return ('' !== $action && !preg_match('~^(?:#|mailto:|javascript:)~i', $action)) || 1 === preg_match('~\b(?:fetch\s*\(|XMLHttpRequest\b|axios\b|\$\.(?:post|ajax)\b)~', $this->handlers($form));
    }

    /**
     * What the design's own script shows when the form is sent.
     *
     * `review` is a part with buttons or links of its own, such as a summary to
     * copy or go back from: the visitor needs it before the message goes. `other`
     * is only words, or a part that cannot be found. A script that opens the mail
     * app has sent the visitor on already, so it shows nothing that counts.
     *
     * @return array{kind:'review'|'other'|'none',part:?SourceNode}
     */
    public function step(SourceNode $form): array
    {
        $none = array('kind' => 'none', 'part' => null);
        $code = $this->handlers($form);
        $mail = str_contains($code, 'mailto:') || 0 === stripos(Whitespace::trim($form->attribute('action') ?? ''), 'mailto:');
        if ($mail && preg_match('~\blocation(?:\.href)?\s*=(?!=)|\blocation\.(?:assign|replace)\(|\bwindow\.open\(|\.click\(\)~', $code)) return $none;
        preg_match_all('~((?:[\w$.]+)?\([^()]*\)|[\w$]+)\.(?:hidden\s*=\s*(?:false|!1)|show(?:Modal|Popover)?\(|open\s*=\s*(?:true|!0)|removeAttribute\(\s*[\'"`]hidden|style\.(?:display|visibility)\s*=\s*[\'"`](?!none|hidden)|classList\.(?:add|remove|toggle)\()~', $code, $shown);
        $found = $none;
        for ($root = $form; null !== $root->parent; $root = $root->parent);
        foreach (array_unique($shown[1]) as $target) {
            foreach ($this->selectors($target) as $selector) {
                foreach ($root->findAll(static fn(SourceNode $node): bool => self::matches($node, $selector)) as $part) {
                    if (self::holds($part, $form) || 'alert' === $part->attribute('role')) continue;
                    // A script that hears the button's click may keep the form from being sent at all, so the message goes at that press.
                    if (null !== $part->find(self::isControl(...)) && '' === $this->clicks($form)) return array('kind' => 'review', 'part' => $part);
                    if (!in_array($part->tag, array('button', 'a', 'input', 'select', 'textarea'), true)) $found = array('kind' => 'other', 'part' => $part);
                }
            }
        }

        return $found;
    }

    /** Something to use, where a link in the middle of a sentence is only words. */
    private static function isControl(SourceNode $node): bool
    {
        if ('a' === $node->tag) return array() === array_filter($node->parent?->children ?? array(), static fn(SourceNode $next): bool => 'text' === $next->type && !$next->isBlank());

        return 'button' === $node->tag || ('textarea' === $node->tag && null !== $node->attribute('readonly'));
    }

    /** How the scripts find the thing a piece of code names. @return list<string> */
    private function selectors(string $target): array
    {
        if (preg_match('~\(\s*[\'"`]([^\'"`]+)~', $target, $found)) return array($found[1]);
        if (!preg_match('~^[\w$]+$~', $target)) return array();
        preg_match_all('~(?<![\w$.])' . preg_quote($target, '~') . '\s*=\s*[\w$.]*\(\s*[\'"`]([^\'"`]+)~', $this->scripts, $made);

        // A browser knows an element by its id without being told.
        return array() === $made[1] ? array($target) : array_values(array_unique($made[1]));
    }

    /** Whether the last part of a selector fits. A bare word is an id or a tag. */
    private static function matches(SourceNode $node, string $selector): bool
    {
        $last = (string) preg_replace('~^.*[\s>+\~]~s', '', trim($selector));
        if (!$node->isElement() || !preg_match('~^([\w-]*)((?:[#.][\w-]+)*)$~', $last, $parts) || '' === $last) return false;
        if ('' === $parts[2]) return $parts[1] === $node->attribute('id') || $parts[1] === $node->tag;
        preg_match_all('~([#.])([\w-]+)~', $parts[2], $names, PREG_SET_ORDER);
        foreach ($names as $name) if ('#' === $name[1] ? $name[2] !== $node->attribute('id') : !in_array($name[2], explode(' ', $node->classes()), true)) return false;

        return '' === $parts[1] || $parts[1] === $node->tag;
    }

    private static function holds(SourceNode $outer, SourceNode $node): bool
    {
        for ($up = $node; null !== $up; $up = $up->parent) if ($up === $outer) return true;

        return false;
    }

    /** The code that runs when the form is sent, by its own event or by a click on its button, with the functions it calls. */
    public function handlers(SourceNode $form): string
    {
        $code = $form->attribute('onsubmit') . $this->heard('submit', fn(string $target): bool => $this->isAbout($target, $form)) . $this->clicks($form);
        $called = '';
        preg_match_all('~(?<![\w$.])([\w$]+)\s*\(~', $code, $names);
        foreach (array_unique($names[1]) as $name) $called .= "\n" . $this->body($name);

        return $code . $called;
    }

    /** The code that runs when the button that sends the form is clicked. */
    private function clicks(SourceNode $form): string
    {
        $code = '';
        foreach ($form->findAll(static fn(SourceNode $node): bool => in_array(strtolower($node->attribute('type') ?? ('button' === $node->tag ? 'submit' : '')), array('submit', 'image'), true)) as $button) {
            $code .= $button->attribute('onclick') . $this->heard('click', fn(string $target): bool => array() !== array_filter($this->selectors($target), static fn(string $selector): bool => 'button' !== $selector && self::matches($button, (string) preg_replace('~\[[^]]*\]$~', '', $selector))));
        }

        return $code;
    }

    /** What the scripts do on an event of the things asked for. @param \Closure(string):bool $isMeant */
    private function heard(string $event, \Closure $isMeant): string
    {
        $code = '';
        preg_match_all('~([\w$.\]\[()\'"#-]*?)(?:\.(?:addEventListener|on)\(\s*[\'"`]' . $event . '[\'"`]\s*,|\.on' . $event . '\s*=)~', $this->scripts, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($found as $match) {
            if (!$isMeant($match[1][0])) continue;
            $after = $match[0][1] + strlen($match[0][0]);
            $code .= "\n" . (preg_match('~\G\s*([\w$]+)\s*[,);]~', $this->scripts, $name, 0, $after) ? $this->body($name[1]) : $this->block($after));
        }

        return $code;
    }

    /** Whether the thing a script listens to may be this form. When that cannot be seen, it may. */
    private function isAbout(string $target, SourceNode $form): bool
    {
        if (preg_match('~^[\w$]+$~', $target) && preg_match('~(?<![\w$.])' . preg_quote($target, '~') . '\s*=(?!=)([^;\n]{0,200})~', $this->scripts, $made)) $target = $made[1];
        if (!preg_match('~(?:getElementById|querySelector(?:All)?|\$)\(\s*[\'"`]([^\'"`]+)~', $target, $selector)) return true;
        $names = array_filter(array($form->attribute('id') ?? '', ...explode(' ', $form->classes())), static fn(string $name): bool => '' !== $name);
        foreach ($names as $name) if (preg_match('~(?<![\w-])' . preg_quote($name, '~') . '(?![\w-])~', $selector[1])) return true;

        return 1 === preg_match('~(?<![\w#.-])form(?![\w#.-])~', $selector[1]) && !preg_match('~[#.\[]~', $selector[1]);
    }

    private function body(string $function): string
    {
        $name = preg_quote($function, '~');

        return preg_match('~(?<![\w$.])(?:function\s+' . $name . '\s*\(|' . $name . '\s*=\s*(?:async\s*)?(?:function\b|\([^()]*\)\s*=>|[\w$]+\s*=>))~', $this->scripts, $found, PREG_OFFSET_CAPTURE) ? $this->block($found[0][1]) : '';
    }

    /** The first block in braces from here. A brace in a string may make it longer or shorter, which is near enough to look for a word. */
    private function block(int $from): string
    {
        $start = strpos($this->scripts, '{', $from);
        if (false === $start || $start - $from > 200) return substr($this->scripts, $from, 300);
        for ($at = $start, $depth = 0, $length = strlen($this->scripts); $at < $length; ++$at) {
            $at += strcspn($this->scripts, '{}', $at);
            if ($at >= $length) break;
            $depth += '{' === $this->scripts[$at] ? 1 : -1;
            if (0 === $depth) return substr($this->scripts, $start, $at - $start + 1);
        }

        return substr($this->scripts, $start);
    }
}
