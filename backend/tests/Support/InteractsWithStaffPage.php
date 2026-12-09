<?php

declare(strict_types=1);

namespace Tests\Support;

trait InteractsWithStaffPage
{
    protected function staffPageSnapshot(string $component, string $url): string
    {
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8" ?>'.$this->get($url)->assertOk()->getContent());
        foreach ((new \DOMXPath($document))->query('//*[@*[name() = "wire:snapshot"]]') as $element) {
            $snapshot = $element->getAttribute('wire:snapshot');
            if (json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR)['memo']['name'] === $component) {
                return $snapshot;
            }
        }
        self::fail('The requested staff component was not rendered.');
    }

    protected function livewireUpdate(string $snapshot, string $method, array $params = [], array $updates = []): string
    {
        return $this->postJson(app('livewire')->getUpdateUri(), ['components' => [[
            'snapshot' => $snapshot, 'updates' => $updates,
            'calls' => [['path' => '', 'method' => $method, 'params' => $params]],
        ]]], ['X-Livewire' => 'true'])->assertOk()->json('components.0.snapshot');
    }

    protected function performStaffAction(string $component, string $url, string $action, array $data = [], ?string $record = null): void
    {
        $snapshot = $this->staffPageSnapshot($component, $url);
        $mounted = $this->livewireUpdate($snapshot, 'mountAction', [$action, [], $record === null ? [] : ['table' => true, 'recordKey' => $record]]);
        $actions = json_decode($mounted, true, flags: JSON_THROW_ON_ERROR)['data']['mountedActions'][0];
        if ($actions === []) {
            self::assertSame([], $data, 'An action with form data must remain mounted before submission.');

            return;
        }
        $updates = [];
        foreach ($data as $key => $value) {
            $updates['mountedActions.0.data.'.$key] = $value;
        }
        $this->livewireUpdate($mounted, 'callMountedAction', updates: $updates);
    }
}
