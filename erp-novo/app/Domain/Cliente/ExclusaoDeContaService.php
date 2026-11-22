<?php

namespace App\Domain\Cliente;

use App\Domain\Auditoria\RegistroAcao;
use App\Domain\Fiscal\SituacaoNota;
use App\Domain\Tenant\ConexaoDeOwner;
use App\Models\AuditLog;
use App\Models\Cliente\Cliente;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Exclusão da conta pelo PRÓPRIO titular no app (LGPD art. 18, VI — PIE P2-B-05,
 * decisão do dono de 21/11, sujeita à validação jurídica).
 *
 * Antes o "Excluir conta" só desativava: nome, CPF, e-mail, nascimento,
 * telefones, endereços e o usuário ficavam, e o app prometia "remover
 * permanentemente". Agora:
 *
 *  - APAGA: e-mail, nascimento, RG, sexo, observações, endereço do cadastro,
 *    todos os telefones, endereços de entrega e traços de identidade, as
 *    sugestões de duplicidade, o telefone de entrega copiado nos pedidos, os
 *    aparelhos de push, os tokens e a linha de `users` do titular;
 *  - GUARDA nome e CPF/CNPJ só se houver documento fiscal do titular, até
 *    `lgpd_reter_fiscal_ate` (prazo em `config/lgpd.php`). Sem documento
 *    fiscal, o nome vira "Titular excluído" e o CPF some na hora;
 *  - MANTÉM a linha de `clientes` (anonimizada) e os pedidos: são registro da
 *    revenda e `pedidos.cliente_id` é restrictOnDelete.
 *
 * As cópias desses valores na trilha de auditoria também saem — senão o dado
 * "apagado" continuaria a um clique de distância na tela de auditoria. As
 * escritas usam o query builder de propósito: pelo Eloquent, o `Auditavel`
 * gravaria o valor ANTIGO de cada campo apagado numa linha nova da trilha.
 *
 * Tudo numa transação. Idempotente: uma segunda chamada sobre o mesmo cliente
 * não faz nada.
 */
class ExclusaoDeContaService
{
    /** Sempre apagados do cadastro (e das cópias na trilha). */
    private const CAMPOS_PESSOAIS = [
        'email', 'datanascimento', 'rg', 'sexo', 'observacoes', 'fantasia',
        'endereco', 'numero', 'complemento', 'ponto_referencia', 'cep',
        'latitude', 'longitude', 'location_type', 'rua_id', 'bairro_id',
    ];

    /** Guardados enquanto houver documento fiscal no prazo; senão, apagados. */
    private const CAMPOS_FISCAIS = ['nome', 'cpf', 'cnpj', 'inscricao_estadual'];

    /** Nota que chegou à SEFAZ é documento fiscal; rascunho e rejeitada, não. */
    private const SITUACOES_FISCAIS = [
        SituacaoNota::EMITIDA, SituacaoNota::AUTORIZADA, SituacaoNota::DENEGADA, SituacaoNota::CANCELADA,
    ];

    /** @return array<string, mixed> resumo do que foi feito (sem os dados apagados) */
    public function excluirPeloTitular(Cliente $cliente, User $user): array
    {
        if ($cliente->lgpd_excluido_em !== null) {
            return ['ja_excluido' => true];
        }

        // `users` é compartilhada com a equipe: só o usuário do app, ligado a
        // ESTE cliente, pode ser apagado. Conta de equipe que por algum motivo
        // tenha cliente vinculado não perde o acesso ao painel por aqui.
        abort_unless((int) $cliente->user_id === (int) $user->id, 403, 'Conta não pertence ao titular.');
        abort_unless($this->usuarioSoDoApp($user), 403, 'Esta conta também é de equipe; a exclusão é feita pela revenda.');

        return DB::transaction(function () use ($cliente, $user): array {
            $retencao = $this->retencaoFiscalAte($cliente->id);
            $agora = now();

            $apagados = self::CAMPOS_PESSOAIS;
            $limpar = array_fill_keys(self::CAMPOS_PESSOAIS, null);
            if ($retencao === null) {
                $apagados = [...$apagados, ...self::CAMPOS_FISCAIS];
                $limpar = [...$limpar, ...array_fill_keys(self::CAMPOS_FISCAIS, null), 'nome' => (string) config('lgpd.nome_anonimizado')];
            }

            DB::table('clientes')->where('id', $cliente->id)->update($limpar + [
                'ativo' => false,
                'user_id' => null,
                'desativado_em' => $agora,
                'motivo_desativacao' => 'Conta excluída pelo titular no aplicativo (LGPD).',
                'lgpd_excluido_em' => $agora,
                'lgpd_reter_fiscal_ate' => $retencao?->toDateString(),
                'updated_at' => $agora,
            ]);

            $contagem = [
                'telefones' => DB::table('clientetelefones')->where('cliente_id', $cliente->id)->delete(),
                'enderecos' => DB::table('cliente_enderecos')->where('cliente_id', $cliente->id)->delete(),
                'identidades' => DB::table('cliente_identidades')->where('cliente_id', $cliente->id)->delete(),
                'revisoes' => DB::table('cliente_revisoes')
                    ->where(fn ($q) => $q->where('cliente_id', $cliente->id)->orWhere('candidato_id', $cliente->id))
                    ->delete(),
                'aparelhos' => DB::table('app_devices')->where('user_id', $user->id)->delete(),
            ];

            $pedidos = DB::table('pedidos')->where('cliente_id', $cliente->id)->pluck('id')->all();
            DB::table('pedidos')->whereIn('id', $pedidos)->whereNotNull('entrega_telefone')->update(['entrega_telefone' => null]);

            // `alvo` é o rótulo (nome) que o RegistroAcao grava em cada ação.
            $this->limparTrilha('clientes', [$cliente->id], $retencao === null ? [...$apagados, 'alvo'] : $apagados);
            $this->limparTrilha('pedidos', $pedidos, ['entrega_telefone']);
            $this->limparTrilha('users', [$user->id], ['name', 'email']);

            $resumo = [
                'retencao_fiscal_ate' => $retencao?->toDateString(),
                'campos_apagados' => $apagados,
                ...$contagem,
                'pedidos_mantidos' => count($pedidos),
            ];

            // A trilha do ATO, sem nenhum dado apagado: só o que foi feito.
            app(RegistroAcao::class)->registrar(
                Cliente::query()->findOrFail($cliente->id),
                'encerrou_conta',
                'Exclusão de conta pedida pelo titular no aplicativo (LGPD).',
                ['exclusao' => $resumo],
            );

            // POR ÚLTIMO: apagar o usuário leva junto (cascade) a membership que
            // abre a fronteira desta requisição — depois disto a RLS não deixa
            // ler mais nada da revenda. Só o Postgres mostra; no sqlite passa.
            $user->tokens()->delete();
            // Query builder: o `deleted` do Auditavel copiaria nome e e-mail para a trilha.
            DB::table('users')->where('id', $user->id)->delete();

            return $resumo;
        });
    }

    /**
     * Fim da guarda fiscal: apaga nome e CPF dos titulares excluídos cujo prazo
     * venceu. Roda pelo runtime, dentro da empresa (comando diário).
     */
    public function expirarRetencao(int $empresaId, ?CarbonImmutable $hoje = null): int
    {
        $hoje ??= CarbonImmutable::today();
        $ids = DB::table('clientes')
            ->where('empresa_id', $empresaId)
            ->whereNotNull('lgpd_excluido_em')
            ->whereNotNull('lgpd_reter_fiscal_ate')
            ->whereDate('lgpd_reter_fiscal_ate', '<', $hoje->toDateString())
            ->pluck('id')->all();

        foreach ($ids as $id) {
            DB::transaction(function () use ($id): void {
                DB::table('clientes')->where('id', $id)->update([
                    ...array_fill_keys(self::CAMPOS_FISCAIS, null),
                    'nome' => (string) config('lgpd.nome_anonimizado'),
                    'lgpd_reter_fiscal_ate' => null,
                    'updated_at' => now(),
                ]);
                $this->limparTrilha('clientes', [$id], [...self::CAMPOS_FISCAIS, 'alvo']);
            });
        }

        return count($ids);
    }

    /**
     * Data até a qual nome e CPF ficam guardados, ou nulo se não há documento
     * fiscal. Prazo contado do primeiro dia do exercício seguinte ao da última
     * nota (CTN art. 173, I) — o número de anos é configuração.
     */
    private function retencaoFiscalAte(int $clienteId): ?CarbonImmutable
    {
        $ultima = DB::table('notas_fiscais')
            ->where('cliente_id', $clienteId)
            ->whereIn('situacao', array_map(fn (SituacaoNota $s) => $s->value, self::SITUACOES_FISCAIS))
            ->selectRaw('max(coalesce(emitida_em, created_at)) as ultima')
            ->value('ultima');

        if ($ultima === null) {
            return null;
        }

        return CarbonImmutable::parse($ultima)->startOfYear()
            ->addYears(1 + (int) config('lgpd.retencao_fiscal_anos'));
    }

    /**
     * Sem colaborador, sem vínculo de empresa, sem papel e sem `support`: é o
     * usuário que o app criou para o cliente (`ClienteAuthService`). Lido como
     * owner porque o vínculo de equipe pode estar em OUTRA empresa, que a RLS
     * desta requisição esconderia — e o "não achei" aprovaria a exclusão.
     */
    private function usuarioSoDoApp(User $user): bool
    {
        if ($user->support) {
            return false;
        }

        return ConexaoDeOwner::executar(fn (): bool => ! DB::table('colaboradores')->where('user_id', $user->id)->exists()
            && ! DB::table('empresa_user')->where('user_id', $user->id)->exists()
            && ! DB::table('role_user')->where('user_id', $user->id)->exists());
    }

    /**
     * @param  list<int>  $ids
     * @param  list<string>  $campos
     */
    private function limparTrilha(string $entidade, array $ids, array $campos): void
    {
        if ($ids === []) {
            return;
        }

        $fora = array_flip($campos);
        $limpo = fn ($valores) => is_array($valores) ? array_diff_key($valores, $fora) : $valores;

        AuditLog::query()->where('entidade', $entidade)->whereIn('entidade_id', $ids)
            ->orderBy('id')
            ->each(function (AuditLog $log) use ($limpo): void {
                $antes = $limpo($log->antes);
                $depois = $limpo($log->depois);
                if ($antes !== $log->antes || $depois !== $log->depois) {
                    $log->forceFill(['antes' => $antes, 'depois' => $depois])->save();
                }
            });
    }
}
