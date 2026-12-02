<?php

declare(strict_types=1);

namespace Foliore\Tests;

use Foliore\Ai\AiModels;

/**
 * Which of the key's models Settings offers, and which one "The newest"
 * means: the general-purpose ones only, and the best tier of the newest
 * version, whatever OpenAI calls its tiers today.
 */
final class AiModelsTest extends TestCase
{
    public function testOnlyGeneralModelsAreOffered(): void
    {
        $choices = AiModels::choices(self::listed([
            'gpt-5.5', 'gpt-5.5-mini', 'gpt-5.5-2026-04-01', 'gpt-6-luna', 'gpt-6.1-terra', 'gpt-6.2-sol', 'gpt-6.2-astra',
            'gpt-6.2-health', 'gpt-6-finance', 'gpt-5.6-cyber', 'gpt-5.5-codex', 'gpt-realtime-2.1', 'gpt-live-1.1', 'gpt-transcribe',
            'gpt-4.1-nano', 'chatgpt-4o-latest', 'o3', 'o4-mini', 'tts-1', 'text-embedding-3-large',
            'gpt-image-2', 'gpt-image-2.5-flare', 'gpt-image-2.6-flare', 'gpt-image-2.6-sunburst', 'gpt-image-2.6-edit-preview',
        ]));
        $this->assertSame(['gpt-6.2-astra', 'gpt-6.2-sol', 'gpt-6.1-terra', 'gpt-6-luna', 'gpt-5.5', 'gpt-5.5-mini', 'o3', 'o4-mini'],
            array_column($choices['text'], 'id'));
        $this->assertSame(['gpt-image-2.6-sunburst', 'gpt-image-2.6-flare', 'gpt-image-2.5-flare', 'gpt-image-2'], array_column($choices['image'], 'id'));
        $this->assertSame('gpt-6.2-astra', AiModels::newest($choices['text']));
        $this->assertSame('gpt-image-2.6-sunburst', AiModels::newest($choices['image']));
        $this->assertTrue($choices['text'][0]['reasoning']);
    }

    public function testTheNewestIsTheFlagshipOfTheNewestVersion(): void
    {
        $choices = AiModels::choices(self::listed(['gpt-5.5', 'gpt-6', 'gpt-6-mini', 'gpt-6.1-terra', 'gpt-image-1.5', 'gpt-image-2.6']));
        // 6.1 has no flagship, so the newest flagship is GPT-6.
        $this->assertSame(['gpt-6.1-terra', 'gpt-6', 'gpt-6-mini', 'gpt-5.5'], array_column($choices['text'], 'id'));
        $this->assertSame('gpt-6', AiModels::newest($choices['text']));
        $this->assertSame('gpt-image-2.6', AiModels::newest($choices['image']));
        $this->assertSame('gpt-6.1-terra', AiModels::newest(AiModels::choices(self::listed(['gpt-6.1-terra', 'gpt-6-luna']))['text']));
    }

    public function testAKeyWithOnlyOtherNamesStillGetsAList(): void
    {
        // A naming Foliore doesn't know yet: the models are offered, without the ones known to be for another job.
        $choices = AiModels::choices(self::listed(['gpt-7-nova', 'gpt-7-nova-health', 'gpt-7-realtime', 'gpt-image-3-ember']));
        $this->assertSame(['gpt-7-nova'], array_column($choices['text'], 'id'));
        $this->assertSame(['gpt-image-3-ember'], array_column($choices['image'], 'id'));
        $this->assertSame('gpt-7-nova', AiModels::newest($choices['text']));
    }

    /** @return list<array{id: string, created: int}> */
    private static function listed(array $ids): array
    {
        return array_map(static fn (string $id): array => ['id' => $id, 'created' => 1790000000], $ids);
    }
}
