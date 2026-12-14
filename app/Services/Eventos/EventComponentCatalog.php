<?php

declare(strict_types=1);

namespace App\Services\Eventos;

use App\Models\Event;
use Illuminate\Validation\ValidationException;

final class EventComponentCatalog
{
    private const DEFAULTS = [
        'treino' => 'Treino', 'prova' => 'Prova externa', 'competicao' => 'Prova externa',
        'estagio' => 'Estágio', 'convivio' => 'Convívio', 'reuniao' => 'Reunião',
        'evento_interno' => 'Convívio',
    ];

    public static function labels(): array
    {
        return [
            'tarefas' => 'Tarefas e planeamento', 'clubes' => 'Clubes participantes', 'atletas' => 'Atletas',
            'inscricoes' => 'Inscrições', 'financeiro' => 'Financeiro e orçamento', 'patrocinios' => 'Patrocínios',
            'logistica' => 'Logística', 'voluntarios' => 'Voluntários', 'bar' => 'Bar', 'premiacao' => 'Premiação',
            'transportes' => 'Transportes', 'alojamento' => 'Alojamento', 'alimentacao' => 'Alimentação',
            'comunicacao' => 'Comunicação', 'documentos' => 'Documentação', 'resultados' => 'Resultados',
            'relatorio' => 'Relatório final',
        ];
    }

    public static function templates(): array
    {
        return [
            'Prova organizada' => array_values(array_diff(array_keys(self::labels()), ['transportes', 'alojamento'])),
            'Prova externa' => ['tarefas', 'atletas', 'inscricoes', 'financeiro', 'logistica', 'transportes', 'alojamento', 'alimentacao', 'comunicacao', 'documentos', 'resultados', 'relatorio'],
            'Estágio' => ['tarefas', 'atletas', 'inscricoes', 'financeiro', 'patrocinios', 'logistica', 'transportes', 'alojamento', 'alimentacao', 'comunicacao', 'documentos', 'relatorio'],
            'Convívio' => ['tarefas', 'atletas', 'inscricoes', 'financeiro', 'voluntarios', 'alimentacao', 'logistica', 'comunicacao', 'documentos'],
            'Angariação de fundos' => ['tarefas', 'inscricoes', 'financeiro', 'patrocinios', 'logistica', 'voluntarios', 'bar', 'alimentacao', 'comunicacao', 'documentos', 'relatorio'],
            'Treino' => ['atletas', 'comunicacao'],
            'Reunião' => ['tarefas', 'comunicacao', 'documentos'],
            'Simples' => [],
        ];
    }

    public static function payload(): array
    {
        $service = app(EventComponentTemplates::class);

        return [
            'labels' => self::labels(), 'templates' => self::templates(), 'custom' => $service->custom(),
            'baseDefaults' => self::DEFAULTS, 'defaults' => $service->defaults() + self::DEFAULTS,
        ];
    }

    public static function legacy(Event $event): array
    {
        return array_values(array_unique(array_merge(self::templates()[self::DEFAULTS[$event->tipo] ?? 'Simples'], self::dependencies([], $event))));
    }

    public static function initial(string $type): array
    {
        $config = self::payload();
        $name = $config['defaults'][$type] ?? 'Simples';

        return ($config['templates'] + $config['custom'])[$name] ?? [];
    }

    public static function dependencies(array $data, ?Event $event = null): array
    {
        $values = $data + ($event?->getAttributes() ?? []);
        $required = [];
        foreach (['taxa_inscricao', 'custo_inscricao_por_prova', 'custo_inscricao_por_salto', 'custo_inscricao_estafeta'] as $fee) {
            if ((float) ($values[$fee] ?? 0) > 0) {
                $required = ['inscricoes', 'financeiro'];
                break;
            }
        }
        if ($values['transporte_necessario'] ?? false) {
            $required[] = 'transportes';
        }

        return $required;
    }

    public static function prepare(array $data, ?Event $event = null): array
    {
        $confirmed = $data['confirmar_desativacao_financeiro'] ?? false;
        unset($data['confirmar_desativacao_financeiro']);
        $required = self::dependencies($data, $event);
        if (! isset($data['componentes'])) {
            if ($event && $event->componentes === null) {
                return $data;
            }
            $data['componentes'] = array_values(array_unique(array_merge($event?->componentes ?? self::initial($data['tipo']), $required)));
        }

        $parts = $data['componentes'];
        if (array_diff($parts, array_keys(self::labels())) || array_diff($required, $parts)) {
            throw ValidationException::withMessages(['componentes' => 'Verifique as áreas selecionadas. Taxas exigem Inscrições e Financeiro. Transporte necessário exige Transportes.']);
        }
        if ($event && in_array('financeiro', $event->componentes ?? [], true) && ! in_array('financeiro', $parts, true) && ! $confirmed) {
            throw ValidationException::withMessages(['componentes' => 'Confirme a desativação do Financeiro. Os movimentos existentes serão conservados.']);
        }

        return $data;
    }
}
