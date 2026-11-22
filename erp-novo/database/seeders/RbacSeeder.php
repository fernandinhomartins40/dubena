<?php

namespace Database\Seeders;

use App\Domain\Shared\PermissaoCatalogo;
use App\Models\Empresa;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\Concerns\ResolveSenhaSeed;
use Illuminate\Database\Seeder;

/**
 * RBAC inicial (C1) — idempotente.
 *
 * 1. Popula `permissions` a partir do catálogo único (fonte da verdade).
 * 2. Cria papéis-base por grupo: Administrador (tudo), Gerente (tudo menos
 *    exclusões e config de empresa/grupo), Operador (operação do dia a dia),
 *    Entregador (apenas pedidos/monitora — espelha o app).
 * 3. Dá ao admin de bootstrap (DeployAdminSeeder) o papel Administrador na
 *    empresa dele, se ele ainda não tiver papel nenhum lá.
 *
 * Roda após o DeployAdminSeeder (que cria grupo/empresa/admin).
 */
class RbacSeeder extends Seeder
{
    use ResolveSenhaSeed;

    public function run(): void
    {
        $this->sincronizarPermissions();

        // Cria os papéis-base para cada grupo existente (rede).
        foreach (Empresa::query()->distinct()->pluck('grupo_id')->filter() as $grupoId) {
            $this->papeisDoGrupo((int) $grupoId);
        }

        $this->papelDoAdminDeBootstrap();
    }

    /**
     * PIE R3-C — o admin criado no deploy precisa de um PAPEL, não do flag.
     *
     * Desde o F2-05 o `support` deixou de ser bypass quando o enforcement SaaS
     * está ligado: ele só habilita pedir break-glass. O DeployAdminSeeder cria o
     * admin antes de existir papel (este seeder roda depois), então a instalação
     * nova nascia com um administrador que loga e leva 403 em tudo — sem ninguém
     * capaz de criar o primeiro usuário pela tela.
     *
     * Só atribui quando ele não tem papel nenhum na empresa padrão: se o dono já
     * ajustou os papéis dele pela Central de Acessos, o deploy seguinte não
     * desfaz a decisão.
     */
    private function papelDoAdminDeBootstrap(): void
    {
        $admin = User::query()->where('email', $this->emailSeed('ADMIN_SEED_EMAIL', 'admin@gasemcasa.com'))->first();
        if ($admin === null || $admin->empresa_id === null || $admin->grupo_id === null) {
            return;
        }

        if ($admin->roles()->wherePivot('empresa_id', $admin->empresa_id)->exists()) {
            return;
        }

        $papel = Role::query()->where('grupo_id', $admin->grupo_id)->where('nome', 'Administrador')->first();
        if ($papel === null) {
            return;
        }

        $admin->roles()->attach($papel->id, ['empresa_id' => $admin->empresa_id, 'herda_filhos' => true]);
    }

    /**
     * PIE P2-A-01 — papéis padrão de UM grupo, para a revenda criada pelo
     * superadmin. Mesma regra do deploy (uma fonte só): se os papéis padrão
     * mudarem aqui, a revenda nova nasce com a regra nova.
     */
    public function papeisPadraoDoGrupo(int $grupoId): void
    {
        $this->sincronizarPermissions();
        $this->papeisDoGrupo($grupoId);
    }

    /** Garante que TODA chave do catálogo existe na tabela. */
    private function sincronizarPermissions(): void
    {
        foreach (PermissaoCatalogo::comDescricoes() as $chave => $descricao) {
            Permission::query()->updateOrCreate(['chave' => $chave], ['descricao' => $descricao]);
        }
    }

    private function papeisDoGrupo(int $grupoId): void
    {
        $todas = Permission::query()->pluck('id', 'chave'); // chave => id

        // Administrador: tudo.
        $this->role($grupoId, 'Administrador', $todas->values()->all());

        // Gerente: tudo, exceto exclusões, administração de empresa/grupo e a
        // Central de Acessos (usuarios/papeis) — administração de acesso é privilégio
        // do Administrador (default-deny + menor privilégio).
        // A extração da base cadastral completa NÃO entra aqui: sob a LGPD ela
        // é ato do controlador dos dados (o dono da rede), não da gerência
        // operacional. Fica no Administrador, que pode conceder a quem julgar —
        // conceder é decisão consciente, herdar por cargo não é.
        $gerente = $todas->reject(function ($id, string $chave) {
            // Saúde e remuneração do quadro (P2-E-11) seguem a mesma lógica:
            // nascem só no Administrador, e a revenda concede ao Gerente pelo
            // painel se quiser.
            return $chave === 'cliente.export.completo'
                || str_starts_with($chave, 'colaborador.saude.')
                || str_starts_with($chave, 'colaborador.remuneracao.')
                || str_ends_with($chave, '.delete')
                || str_starts_with($chave, 'empresa.')
                || str_starts_with($chave, 'grupo.')
                || str_starts_with($chave, 'usuario.')
                || str_starts_with($chave, 'papel.')
                || str_starts_with($chave, 'unidade.')
                || str_starts_with($chave, 'departamento.')
                || str_starts_with($chave, 'setor.')
                || str_starts_with($chave, 'auditoria.');
        });
        $this->role($grupoId, 'Gerente', $gerente->values()->all());

        // Operador: operação do dia a dia (sem fiscal/empresa/grupo/relatórios sensíveis).
        // Inclui os verbos sensíveis do COTIDIANO do operador (baixar/fechar caixa);
        // estornar e aprovar ficam de fora (default-deny: o admin concede via UI).
        $operador = $todas->filter(function ($id, string $chave) {
            return preg_match('/^(cliente|produto|estoque|pedido|financeiro|caixa|convenio|valegas|comodato)\.(view|create|edit)$/', $chave) === 1
                || in_array($chave, ['financeiro.baixar', 'caixa.fechar', 'logistica.view', 'logistica.distribuir', 'monitora.view', 'missao.view'], true);
        });
        $this->role($grupoId, 'Operador', $operador->values()->all());

        // Entregador: espelha o app (pedido + monitora, somente leitura/edição de status).
        $entregador = $todas->filter(function ($id, string $chave) {
            return in_array($chave, ['pedido.view', 'pedido.edit', 'monitora.view'], true);
        });
        $this->role($grupoId, 'Entregador', $entregador->values()->all());
    }

    /**
     * Cria/atualiza um papel do grupo e sincroniza suas permissões.
     *
     * @param  list<int>  $permissionIds
     */
    private function role(int $grupoId, string $nome, array $permissionIds): void
    {
        $role = Role::query()->updateOrCreate(
            ['grupo_id' => $grupoId, 'nome' => $nome],
            ['descricao' => "Papel {$nome} (gerado pelo RbacSeeder)"],
        );

        $role->permissions()->sync($permissionIds);
    }
}
