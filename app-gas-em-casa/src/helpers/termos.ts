/**
 * Termos do app no marketplace (PIE P2-B-07, dono 21/11).
 *
 * Dois termos, servidos pelo ERP em `GET app/v1/termos`: o da PLATAFORMA (aceito
 * uma vez) e o da REVENDA escolhida (aceito a cada revenda nova e sempre que o
 * texto dela mudar). O aceite fica guardado no aparelho por versão e vai no
 * corpo do login/cadastro, onde o servidor o registra (quem, versão, quando).
 *
 * Funções puras: o app não tem renderização em teste, então o que decide "pode
 * aceitar" e "precisa aceitar de novo" mora aqui, provado pelo vitest.
 */

export interface TermoTexto {
    versao: string
    titulo: string
    texto: string
}

export interface TermosVigentes {
    plataforma: TermoTexto & { url_privacidade: string }
    revenda: (TermoTexto & { empresa_id: number; nome: string; padrao: boolean }) | null
}

export interface TermosAceitos {
    plataforma?: string
    /** versão aceita por empresa_id */
    revenda?: Record<string, string>
}

/** Falta aceitar algo que está vigente para esta revenda? */
export function termosPendentes(vigentes: TermosVigentes, aceitos: TermosAceitos | null | undefined): boolean {
    if (aceitos?.plataforma !== vigentes.plataforma.versao) return true
    if (!vigentes.revenda) return false
    return aceitos?.revenda?.[String(vigentes.revenda.empresa_id)] !== vigentes.revenda.versao
}

/** O aceite do que está na tela — preserva o das outras revendas. */
export function aceitar(vigentes: TermosVigentes, aceitos: TermosAceitos | null | undefined): TermosAceitos {
    const revenda = { ...(aceitos?.revenda ?? {}) }
    if (vigentes.revenda) revenda[String(vigentes.revenda.empresa_id)] = vigentes.revenda.versao
    return { plataforma: vigentes.plataforma.versao, revenda }
}

/** O bloco `termos` do corpo de `cliente/login` e `cliente/cadastro`. */
export function termosDoLogin(
    aceitos: TermosAceitos | null | undefined,
    empresaId: number | null | undefined,
): { plataforma?: string; revenda?: string } {
    const revenda = empresaId != null ? aceitos?.revenda?.[String(empresaId)] : undefined
    return {
        ...(aceitos?.plataforma ? { plataforma: aceitos.plataforma } : {}),
        ...(revenda ? { revenda } : {}),
    }
}

/** 422 do login porque o texto mudou entre a leitura e o envio. */
export function erroDeTermosVencidos(err: { status?: number; errors?: Record<string, unknown> } | null | undefined): boolean {
    return err?.status === 422 && !!err.errors && Object.keys(err.errors).some((k) => k.startsWith("termos"))
}

/** Parágrafos do texto (o servidor manda texto puro, separado por linha em branco). */
export function paragrafos(texto: string | null | undefined): string[] {
    return (texto ?? "")
        .split(/\n\s*\n/)
        .map((p) => p.trim())
        .filter(Boolean)
}
