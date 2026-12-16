<?php

namespace App\ContractEngine\Components;

use App\Auth\StaffContracts;
use App\Support\ContractContext;

/**
 * Every connection between fields in the contracts the signed-in person may see, worked out from the same board the builder shows
 * (the answers BlueprintConnections checks: a field takes its choices from another, or is different for each choice of another).
 * Nothing here writes; changes go through the builder's save (CanvasEdits and ContractParts::saveMany).
 */
final class Relationships
{
    public const FROM = 'from';

    public const VARY = 'vary';

    public const SET_IN = 'set_in';

    public const BUILT_IN = 'built_in';

    public const HOWS = [self::FROM => 'takes its choices from', self::VARY => 'is different for each', self::SET_IN => 'is set in Allowance set-up'];

    public function __construct(private readonly ContractContext $context, private readonly ContractBoards $boards) {}

    /**
     * @return list<array{slug: string, name: string, relationships: list<array<string, mixed>>, sources: list<array<string, mixed>>, targets: list<array<string, mixed>>}>
     */
    public function all(): array
    {
        $out = [];

        foreach (StaffContracts::query()->orderBy('name')->get() as $contract) {
            $out[] = $this->context->run($contract, fn (): array => ['slug' => (string) $contract->slug, 'name' => (string) $contract->name, ...$this->read()]);
        }

        return $out;
    }

    /**
     * The links the engine makes by itself (ComponentCatalogue::builtInLinks) for the ready-made cards this contract holds. They are read only.
     *
     * @param  list<array<string, mixed>>  $cards
     * @return list<array<string, mixed>>
     */
    private function builtIn(array $cards): array
    {
        $rows = [];

        foreach (ComponentCatalogue::builtInLinks() as $link) {
            foreach ($cards as $card) {
                if ($card['component'] === $link['component']) {
                    $rows[] = ['card' => $card['id'], 'field' => 'b:'.$link['field'], 'this' => $card['name'].' › '.$link['label'], 'how' => self::BUILT_IN, 'sentence' => $link['how'], 'that' => ComponentCatalogue::label($link['to']['component'], $link['to']['field']), 'targetCard' => null, 'targetField' => null, 'builtIn' => true];
                }
            }
        }

        return $rows;
    }

    /**
     * @return array{relationships: list<array<string, mixed>>, sources: list<array<string, mixed>>, targets: list<array<string, mixed>>}
     */
    private function read(): array
    {
        $cards = $this->boards->board(false)['cards'];
        $names = [];

        foreach ($cards as $card) {
            foreach ($card['fields'] as $field) {
                $names[$card['id'].'|'.$field['id']] = $card['name'].' › '.$field['label'];
            }
        }

        $relationships = [];
        $sources = [];
        $targets = [];

        foreach ($cards as $card) {
            foreach ($card['fields'] as $field) {
                $here = $card['name'].' › '.$field['label'];
                $pickList = $field['type'] === 'choice';
                $varies = in_array($field['type'], ['number', 'money', 'yes_no'], true);

                // A built-in pick list is fixed by the portal; a built-in number is different for each only where its engine supports it.
                if (($pickList && ! $field['engine']) || ($varies && (! $field['engine'] || $field['varyOnly']))) {
                    $sources[] = ['card' => $card['id'], 'field' => $field['id'], 'label' => $here, 'hows' => [$pickList ? self::FROM : self::VARY], 'builtIn' => $field['engine']];
                }

                if ($pickList || $field['list']) {
                    $targets[] = ['card' => $card['id'], 'field' => $field['id'], 'label' => $here];
                }

                foreach ([self::FROM => $field['from'], self::VARY => $field['vary']] as $how => $target) {
                    if ($target !== null) {
                        $relationships[] = ['card' => $card['id'], 'field' => $field['id'], 'this' => $here, 'how' => $how, 'sentence' => self::HOWS[$how], 'that' => $names[$target['card'].'|'.$target['field']] ?? 'a field that is no longer here', 'targetCard' => $target['card'], 'targetField' => $target['field']];
                    }
                }

                if ($field['varySetIn']) {
                    $relationships[] = ['card' => $card['id'], 'field' => $field['id'], 'this' => $here, 'how' => self::SET_IN, 'sentence' => self::HOWS[self::SET_IN], 'that' => '', 'targetCard' => null, 'targetField' => null];
                }
            }
        }

        return ['relationships' => [...$relationships, ...$this->builtIn($cards)], 'sources' => $sources, 'targets' => $targets];
    }
}
