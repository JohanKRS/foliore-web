<?php

declare(strict_types=1);

namespace Foliore\Ai;

/**
 * What each voice says as its sample in Settings › AI, in the language the
 * voice conversation speaks, so the person hears it as they will in the
 * reader. The voice conversation's own model says it.
 */
final class VoiceSamples
{
    /** The languages a sample can be in: the language's English name, for the model, and the sentence, with {voice}. */
    private const SENTENCES = [
        'pt-BR' => ['Brazilian Portuguese', 'Olá! Eu sou {voice}. Pode me perguntar o que quiser sobre o livro que você está lendo.'],
        'pt-PT' => ['European Portuguese', 'Olá! Sou {voice}. Pode perguntar-me o que quiser sobre o livro que está a ler.'],
        'en-US' => ['American English', "Hi! I'm {voice}. Ask me anything about the book you're reading."],
        'en-GB' => ['British English', "Hello! I'm {voice}. Ask me anything about the book you're reading."],
        'es' => ['Spanish', '¡Hola! Soy {voice}. Pregúntame lo que quieras sobre el libro que estás leyendo.'],
        'fr' => ['French', 'Bonjour ! Je suis {voice}. Posez-moi toutes vos questions sur le livre que vous lisez.'],
        'de' => ['German', 'Hallo! Ich bin {voice}. Frag mich alles über das Buch, das du gerade liest.'],
        'it' => ['Italian', 'Ciao! Sono {voice}. Chiedimi quello che vuoi sul libro che stai leggendo.'],
        'nl' => ['Dutch', 'Hallo! Ik ben {voice}. Vraag me alles over het boek dat je aan het lezen bent.'],
        'pl' => ['Polish', 'Cześć! Jestem {voice}. Zapytaj mnie o wszystko, co dotyczy książki, którą czytasz.'],
        'sv' => ['Swedish', 'Hej! Jag heter {voice}. Fråga mig vad du vill om boken du läser.'],
        'da' => ['Danish', 'Hej! Jeg hedder {voice}. Spørg mig om alt om den bog, du læser.'],
        'nb' => ['Norwegian Bokmål', 'Hei! Jeg heter {voice}. Spør meg om hva som helst om boken du leser.'],
        'fi' => ['Finnish', 'Hei! Olen {voice}. Kysy minulta mitä tahansa kirjasta, jota luet.'],
        'cs' => ['Czech', 'Ahoj! Jsem {voice}. Zeptej se mě na cokoli o knize, kterou právě čteš.'],
        'el' => ['Greek', 'Γεια σου! Είμαι η φωνή {voice}. Ρώτησέ με ό,τι θέλεις για το βιβλίο που διαβάζεις.'],
        'tr' => ['Turkish', 'Merhaba! Ben {voice}. Okuduğun kitap hakkında bana istediğini sorabilirsin.'],
        'ru' => ['Russian', 'Привет! Я {voice}. Спрашивайте что угодно о книге, которую вы читаете.'],
        'uk' => ['Ukrainian', 'Привіт! Я {voice}. Питайте що завгодно про книжку, яку ви читаєте.'],
        'ar' => ['Arabic', 'مرحبًا! أنا {voice}. اسألني ما تشاء عن الكتاب الذي تقرؤه.'],
        'he' => ['Hebrew', 'שלום! אני {voice}. אפשר לשאול אותי כל דבר על הספר שאתם קוראים.'],
        'hi' => ['Hindi', 'नमस्ते! मैं {voice} हूँ। आप जो किताब पढ़ रहे हैं, उसके बारे में मुझसे कुछ भी पूछिए।'],
        'id' => ['Indonesian', 'Halo! Saya {voice}. Tanyakan apa saja tentang buku yang sedang kamu baca.'],
        'vi' => ['Vietnamese', 'Xin chào! Mình là {voice}. Hãy hỏi mình bất cứ điều gì về cuốn sách bạn đang đọc.'],
        'th' => ['Thai', 'สวัสดี! ฉันชื่อ {voice} ถามอะไรก็ได้เกี่ยวกับหนังสือที่คุณกำลังอ่านอยู่'],
        'ja' => ['Japanese', 'こんにちは。{voice}です。いま読んでいる本のことなら、なんでも聞いてください。'],
        'ko' => ['Korean', '안녕하세요! 저는 {voice}입니다. 읽고 있는 책에 대해 무엇이든 물어보세요.'],
        'zh-CN' => ['Mandarin Chinese', '你好！我是 {voice}。关于你正在读的书，想问什么都可以问我。'],
    ];
    /** A language without a region, as most of its readers speak it. */
    private const REGIONS = ['pt' => 'pt-BR', 'en' => 'en-US', 'zh' => 'zh-CN', 'no' => 'nb', 'nn' => 'nb'];

    /** The language of the sample for a BCP 47 tag: itself, its usual region, its language alone, or English. */
    public static function language(string $tag): string
    {
        $tag = trim($tag);
        foreach (array_keys(self::SENTENCES) as $code) {
            if (strcasecmp($code, $tag) === 0) {
                return $code;
            }
        }
        $base = strtolower(explode('-', $tag)[0]);
        if (isset(self::REGIONS[$base])) {
            return self::REGIONS[$base];
        }
        return isset(self::SENTENCES[$base]) ? $base : 'en-US';
    }

    /**
     * The locale Gemini's Live API speaks a language with (its accent), for
     * a language as language() gives it; null for one it has no locale for,
     * which it speaks from the instructions.
     */
    public static function liveLocale(string $language): ?string
    {
        return [
            'pt-BR' => 'pt-BR', 'en-US' => 'en-US', 'en-GB' => 'en-GB', 'es' => 'es-ES', 'fr' => 'fr-FR', 'de' => 'de-DE', 'it' => 'it-IT',
            'nl' => 'nl-NL', 'pl' => 'pl-PL', 'tr' => 'tr-TR', 'ru' => 'ru-RU', 'ar' => 'ar-XA', 'hi' => 'hi-IN', 'id' => 'id-ID', 'vi' => 'vi-VN',
            'th' => 'th-TH', 'ja' => 'ja-JP', 'ko' => 'ko-KR', 'zh-CN' => 'cmn-CN',
        ][$language] ?? null;
    }

    /** The language's name in English, for the model, for a language as language() gives it. */
    public static function name(string $language): string
    {
        return (self::SENTENCES[$language] ?? self::SENTENCES['en-US'])[0];
    }

    /** What the voice conversation's model is told for a sample: the one sentence to say, and how. */
    public static function instructions(string $voice, string $language): string
    {
        [$name, $sentence] = self::SENTENCES[$language] ?? self::SENTENCES['en-US'];
        return 'You are a voice sample in an app\'s settings. When asked to respond, say exactly this sentence in ' . $name
            . ', naturally and warmly, as a friendly companion talking about a book, at an easy pace, and say nothing else: '
            . str_replace('{voice}', ucfirst($voice), $sentence);
    }
}
