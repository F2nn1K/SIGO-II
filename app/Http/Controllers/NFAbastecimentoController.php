<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Models\Abastecimento;

class NFAbastecimentoController extends Controller
{
    public function index()
    {
        return view('frota.nf-abastecimento.index');
    }

    public function finalizar(Request $request)
    {
        // Aceitar novo formato com ids separados por origem e manter compatibilidade com o antigo
        $data = $request->validate([
            'numero_nf' => ['required','string','max:50'],
            'cupons' => ['required','array'],
            'ids_frota' => ['nullable','array'],
            'ids_frota.*' => ['integer'],
            'ids_roc' => ['nullable','array'],
            'ids_roc.*' => ['integer'],
            'abastecimento_ids' => ['nullable','array'],
            'abastecimento_ids.*' => ['integer'],
        ]);

        $idsFrota = collect($data['ids_frota'] ?? [])->map(fn($v) => (int) $v)->filter();
        $idsRoc = collect($data['ids_roc'] ?? [])->map(fn($v) => (int) $v)->filter();
        if ($idsFrota->isEmpty() && $idsRoc->isEmpty()) {
            $antigos = collect($data['abastecimento_ids'] ?? [])->map(fn($v) => (int) $v)->filter();
            $idsFrota = $antigos->values();
            $idsRoc = $antigos->values();
        }
        if ($idsFrota->isEmpty() && $idsRoc->isEmpty()) {
            return response()->json(['ok'=>false,'message'=>'Nenhum item selecionado.'], 422);
        }

        // Buscar tanto da frota quanto da roçagem separadamente para evitar colisão de IDs
        $frota = $idsFrota->isNotEmpty()
            ? Abastecimento::whereIn('id', $idsFrota)->get()
            : collect();
        $rocagem = collect();
        try {
            if (Schema::hasTable('rocagem_abastecimentos')) {
                $rocagem = $idsRoc->isNotEmpty()
                    ? DB::table('rocagem_abastecimentos')->whereIn('id', $idsRoc)->get()
                    : collect();
            }
        } catch (\Throwable $e) { /* ignore */ }
        $rows = $frota->concat($rocagem);
        if ($rows->isEmpty()) {
            return response()->json(['ok'=>false,'message'=>'Nenhum abastecimento encontrado.'], 422);
        }

        // Garantir que todos os IDs enviados existem em pelo menos uma das fontes
        $idsSolicitados = $idsFrota->concat($idsRoc)->values();
        $idsEncontrados = $rows->pluck('id')->map(function($v){ return (int) $v; });
        $faltantes = $idsSolicitados->diff($idsEncontrados)->values();
        if ($faltantes->isNotEmpty()) {
            return response()->json([
                'ok' => false,
                'message' => 'Alguns abastecimentos não foram encontrados: '.implode(', ', $faltantes->all())
            ], 422);
        }

        // Validar que cada abastecimento possui cupom
        $cupons = $data['cupons'];
        foreach ($frota as $row) {
            $k1 = 'f-'.$row->id; $k2 = (string) $row->id; // compatibilidade
            if ((!isset($cupons[$k1]) || trim($cupons[$k1]) === '') && (!isset($cupons[$k2]) || trim($cupons[$k2]) === '')) {
                return response()->json(['ok'=>false,'message'=>'Informe o número do cupom para todos os abastecimentos.'], 422);
            }
        }
        foreach ($rocagem as $row) {
            $k1 = 'r-'.$row->id; $k2 = (string) $row->id; // compatibilidade
            if ((!isset($cupons[$k1]) || trim($cupons[$k1]) === '') && (!isset($cupons[$k2]) || trim($cupons[$k2]) === '')) {
                return response()->json(['ok'=>false,'message'=>'Informe o número do cupom para todos os abastecimentos.'], 422);
            }
        }

        $totalValor = (float) ($frota->sum('valor') + $rocagem->sum('valor'));
        $totalLitros = (float) ($frota->sum('litros') + $rocagem->sum('litros'));
        $usuarioId = Auth::id();

        $loteId = null;
        if (Schema::hasTable('nf_abastecimento_lotes') && Schema::hasTable('nf_abastecimento_itens')) {
            try {
                DB::transaction(function () use (&$loteId, $usuarioId, $data, $frota, $rocagem, $totalLitros, $totalValor, $cupons) {
                    // Monta dados do lote com base nas colunas existentes
                    $loteData = [ 'created_at' => now(), 'updated_at' => now() ];
                    if (Schema::hasColumn('nf_abastecimento_lotes', 'user_id')) $loteData['user_id'] = $usuarioId;
                    if (Schema::hasColumn('nf_abastecimento_lotes', 'numero_cupom')) $loteData['numero_cupom'] = '';
                    if (Schema::hasColumn('nf_abastecimento_lotes', 'numero_nf')) $loteData['numero_nf'] = $data['numero_nf'];
                    if (Schema::hasColumn('nf_abastecimento_lotes', 'total_litros')) $loteData['total_litros'] = $totalLitros;
                    if (Schema::hasColumn('nf_abastecimento_lotes', 'total_valor')) $loteData['total_valor'] = $totalValor;
                    if (Schema::hasColumn('nf_abastecimento_lotes', 'qtd_itens')) $loteData['qtd_itens'] = ($frota->count() + $rocagem->count());

                    $loteId = DB::table('nf_abastecimento_lotes')->insertGetId($loteData);

                    // 1) Inserir itens da FROTA (abastecimento_id preenchido)
                    $idsInseridosFrota = [];
                    foreach ($frota as $r) {
                        $preco = (isset($r->preco_litro) && $r->preco_litro) ? (float) $r->preco_litro : ((float) $r->valor / max(1, (float) $r->litros));
                        $veiculoId = isset($r->vehicle_id) ? (int) $r->vehicle_id : null;
                        $km = isset($r->km) && is_numeric($r->km) ? (int) $r->km : 0;
                        $dataAbast = isset($r->data) ? $r->data : (isset($r->created_at) ? \Carbon\Carbon::parse($r->created_at)->toDateString() : now()->toDateString());
                        $posto = isset($r->posto) ? $r->posto : null;
                        // Cupom digitado pelo usuário (compat: aceita chave 'f-<id>' ou '<id>')
                        $cupomKey1 = 'f-'.$r->id; $cupomKey2 = (string) $r->id;
                        $cupomNumero = isset($cupons[$cupomKey1]) && trim($cupons[$cupomKey1]) !== ''
                            ? trim($cupons[$cupomKey1])
                            : (isset($cupons[$cupomKey2]) ? trim($cupons[$cupomKey2]) : '');

                        $abastecimentoIdParaItem = (int) $r->id;
                        if (in_array($abastecimentoIdParaItem, $idsInseridosFrota, true)) continue;
                        $idsInseridosFrota[] = $abastecimentoIdParaItem;

                        $item = [ 'lote_id' => $loteId, 'created_at' => now(), 'updated_at' => now() ];
                        if (Schema::hasColumn('nf_abastecimento_itens', 'abastecimento_id')) $item['abastecimento_id'] = $abastecimentoIdParaItem;
                        if (Schema::hasColumn('nf_abastecimento_itens', 'veiculo_id')) $item['veiculo_id'] = $veiculoId;
                        if (Schema::hasColumn('nf_abastecimento_itens', 'data')) $item['data'] = $dataAbast;
                        if (Schema::hasColumn('nf_abastecimento_itens', 'km')) $item['km'] = $km;
                        if (Schema::hasColumn('nf_abastecimento_itens', 'litros')) $item['litros'] = (float) $r->litros;
                        if (Schema::hasColumn('nf_abastecimento_itens', 'valor')) $item['valor'] = (float) $r->valor;
                        if (Schema::hasColumn('nf_abastecimento_itens', 'preco_litro')) $item['preco_litro'] = (float) $preco;
                        if (Schema::hasColumn('nf_abastecimento_itens', 'posto')) $item['posto'] = $posto;
                        // Armazenar número do cupom, se existir alguma coluna disponível
                        if (Schema::hasColumn('nf_abastecimento_itens', 'numero_cupom')) $item['numero_cupom'] = $cupomNumero;
                        elseif (Schema::hasColumn('nf_abastecimento_itens', 'cupom')) $item['cupom'] = $cupomNumero;
                        elseif (Schema::hasColumn('nf_abastecimento_itens', 'num_cupom')) $item['num_cupom'] = $cupomNumero;

                        DB::table('nf_abastecimento_itens')->insert($item);
                    }

                    // 2) Inserir itens da ROÇAGEM (abastecimento_id = NULL, com referência rocagem_abastecimento_id)
                    $idsInseridosRoc = [];
                    foreach ($rocagem as $r) {
                        $preco = (isset($r->preco_litro) && $r->preco_litro) ? (float) $r->preco_litro : ((float) $r->valor / max(1, (float) $r->litros));
                        $dataAbast = isset($r->data) ? $r->data : (isset($r->created_at) ? \Carbon\Carbon::parse($r->created_at)->toDateString() : now()->toDateString());
                        $posto = isset($r->posto) ? $r->posto : null;
                        // Cupom digitado pelo usuário (compat: aceita chave 'r-<id>' ou '<id>')
                        $cupomKey1 = 'r-'.$r->id; $cupomKey2 = (string) $r->id;
                        $cupomNumero = isset($cupons[$cupomKey1]) && trim($cupons[$cupomKey1]) !== ''
                            ? trim($cupons[$cupomKey1])
                            : (isset($cupons[$cupomKey2]) ? trim($cupons[$cupomKey2]) : '');

                        $rocId = (int) $r->id;
                        if (in_array($rocId, $idsInseridosRoc, true)) continue;
                        $idsInseridosRoc[] = $rocId;

                        $item = [ 'lote_id' => $loteId, 'created_at' => now(), 'updated_at' => now() ];
                        if (Schema::hasColumn('nf_abastecimento_itens', 'abastecimento_id')) $item['abastecimento_id'] = null;
                        if (Schema::hasColumn('nf_abastecimento_itens', 'rocagem_abastecimento_id')) $item['rocagem_abastecimento_id'] = $rocId;
                        if (Schema::hasColumn('nf_abastecimento_itens', 'data')) $item['data'] = $dataAbast;
                        if (Schema::hasColumn('nf_abastecimento_itens', 'km')) $item['km'] = 0;
                        if (Schema::hasColumn('nf_abastecimento_itens', 'litros')) $item['litros'] = (float) $r->litros;
                        if (Schema::hasColumn('nf_abastecimento_itens', 'valor')) $item['valor'] = (float) $r->valor;
                        if (Schema::hasColumn('nf_abastecimento_itens', 'preco_litro')) $item['preco_litro'] = (float) $preco;
                        if (Schema::hasColumn('nf_abastecimento_itens', 'posto')) $item['posto'] = $posto;
                        // Armazenar número do cupom, se existir alguma coluna disponível
                        if (Schema::hasColumn('nf_abastecimento_itens', 'numero_cupom')) $item['numero_cupom'] = $cupomNumero;
                        elseif (Schema::hasColumn('nf_abastecimento_itens', 'cupom')) $item['cupom'] = $cupomNumero;
                        elseif (Schema::hasColumn('nf_abastecimento_itens', 'num_cupom')) $item['num_cupom'] = $cupomNumero;

                        DB::table('nf_abastecimento_itens')->insert($item);
                    }
                });
            } catch (\Throwable $e) {
                return response()->json(['ok'=>false,'message'=>'Falha ao consolidar NF/itens: '.$e->getMessage()], 500);
            }
        }

        return response()->json([
            'ok' => true,
            'lote_id' => $loteId,
            'consolidado' => [
                'usuario_id' => $usuarioId,
                'numero_nf' => $data['numero_nf'],
                'abastecimento_ids' => $rows->pluck('id')->all(),
                'cupons' => array_map('strval', $data['cupons']),
                'resumo' => [
                    'quantidade' => $rows->count(),
                    'total_litros' => $totalLitros,
                    'total_valor' => $totalValor,
                ],
            ],
        ]);
    }

    /**
     * Retorna IDs da roçagem já consolidados em NF (para o período informado) para filtragem no frontend
     */
    public function rocagemConsolidados(Request $request)
    {
        if (!Schema::hasTable('nf_abastecimento_itens')) {
            return ['ids' => [], 'keys' => []];
        }
        $ids = collect();
        $keys = collect();

        if (Schema::hasColumn('nf_abastecimento_itens', 'rocagem_abastecimento_id')) {
            $qIds = \DB::table('nf_abastecimento_itens')
                ->select('rocagem_abastecimento_id as id')
                ->whereNotNull('rocagem_abastecimento_id');
            if ($request->filled('data_inicio')) $qIds->whereDate('data', '>=', $request->input('data_inicio'));
            if ($request->filled('data_fim')) $qIds->whereDate('data', '<=', $request->input('data_fim'));
            $ids = $qIds->pluck('id')->map(function($v){ return (int) $v; });
        }

        // Gerar chaves de comparação por data+litros+valor+posto para casos sem coluna dedicada
        $qKeys = \DB::table('nf_abastecimento_itens')
            ->select('data','litros','valor','posto')
            ->whereNull('abastecimento_id');
        if ($request->filled('data_inicio')) $qKeys->whereDate('data', '>=', $request->input('data_inicio'));
        if ($request->filled('data_fim')) $qKeys->whereDate('data', '<=', $request->input('data_fim'));
        $rows = $qKeys->get();
        foreach ($rows as $r) {
            $data = $r->data ? \Carbon\Carbon::parse($r->data)->toDateString() : null;
            $litros = number_format((float) $r->litros, 3, '.', '');
            $valor = number_format((float) $r->valor, 2, '.', '');
            $posto = strtolower(trim((string) $r->posto));
            $keys->push($data.'|'.$litros.'|'.$valor.'|'.$posto);
        }

        return [
            'ids' => $ids->values(),
            'keys' => $keys->values(),
        ];
    }

    /** Cadastra abastecimento avulso (sem veículo cadastrado) */
    public function salvarAvulso(Request $request)
    {
        $data = $request->validate([
            'tipo_combustivel' => ['required','in:gasolina,etanol,diesel,gnv'],
            'placa' => ['nullable','string','max:20'],
            'motorista' => ['nullable','string','max:150'],
            'litros' => ['required','numeric','min:0.01'],
            'valor' => ['required','numeric','min:0.01'],
            'posto' => ['nullable','string','max:150'],
            'observacoes' => ['nullable','string','max:1000'],
        ]);

        // Inserir na tabela abastecimentos sem vincular a veículo do sistema
        $row = [
            'vehicle_id' => null,
            'user_id' => auth()->id(),
            'data' => now()->toDateString(),
            'km' => 0,
            'litros' => $data['litros'],
            'valor' => $data['valor'],
            'preco_litro' => round($data['valor'] / max(0.01, (float)$data['litros']), 3),
            'tipo_combustivel' => $data['tipo_combustivel'],
            // Posto: preferir o informado; senão, fallback antigo
            'posto' => ($data['posto'] ?? null) !== null && trim($data['posto']) !== ''
                ? trim($data['posto'])
                : ($data['placa'] ? ('AVULSO - '.$data['placa']) : 'AVULSO'),
            // Observações: preferir o informado; senão, incluir motorista se houver
            'observacoes' => (isset($data['observacoes']) && trim($data['observacoes']) !== '')
                ? trim($data['observacoes'])
                : (isset($data['motorista']) && $data['motorista'] !== '' ? ('Motorista: '.$data['motorista']) : null),
            'created_at' => now(),
            'updated_at' => now(),
        ];

        // Se existirem colunas específicas para avulso, preenche-las
        try {
            if (Schema::hasColumn('abastecimentos', 'placa_avulsa')) {
                $row['placa_avulsa'] = $data['placa'] ?: null;
            }
            if (Schema::hasColumn('abastecimentos', 'motorista')) {
                $row['motorista'] = $data['motorista'] ?: null;
            }
        } catch (\Throwable $e) { /* ignora detecção */ }

        try {
            $id = DB::table('abastecimentos')->insertGetId($row);
            return response()->json(['ok'=>true,'id'=>$id]);
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            if (stripos($msg, "'vehicle_id' doesn't have a default") !== false || stripos($msg, 'vehicle_id cannot be null') !== false) {
                return response()->json([
                    'ok' => false,
                    'message' => "Para salvar avulso, a coluna vehicle_id precisa aceitar NULL. Rode: ALTER TABLE abastecimentos MODIFY vehicle_id BIGINT(20) UNSIGNED NULL;"
                ], 422);
            }
            return response()->json(['ok'=>false,'message'=>'Erro ao salvar avulso: '.$msg], 500);
        }
    }
}


