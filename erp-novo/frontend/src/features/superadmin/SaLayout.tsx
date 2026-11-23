import { useTheme } from '@/lib/theme'
import { ResponsiveSidebar } from '@/layouts/ResponsiveSidebar'
import { NOME_DA_PLATAFORMA } from '@/lib/marca'
import { ModuleFinder, RouteTrail } from '@/layouts/ModuleFinder'
import { usePreference } from '@/lib/usePreference'
import { useState, type ReactNode } from 'react'
import { NavLink, useNavigate } from 'react-router-dom'
import {
  LayoutDashboard, Building2, Package, MapPin, ScrollText, LogOut, ShieldCheck,
  Menu as MenuIcon, ChevronLeft, ChevronDown, Moon, Sun, DatabaseZap, Receipt, UserCog,
} from 'lucide-react'
import {
  Button, Tooltip,
  DropdownMenu, DropdownMenuTrigger, DropdownMenuContent, DropdownMenuItem,
  DropdownMenuLabel, DropdownMenuSeparator, Badge,
} from '@/components/ui'
import { cn } from '@/lib/cn'
import { useSaAuth } from './auth'
import { ehDono } from './api'

/**
 * Shell do SuperAdmin (P4) — MESMO layout do AppShell do ERP (sidebar escura com
 * grupos, colapsável no desktop, drawer no mobile, topbar com tema e usuário),
 * adaptado ao contexto de PLATAFORMA: sem EmpresaSwitcher (é cross-tenant) e com
 * o selo "Plataforma" sempre visível para deixar claro onde se está.
 */
interface NavItem {
  label: string
  to: string
  end?: boolean
  icon: ReactNode
  group: string
  /** PIE decisão 9 — só o dono vê (o backend barra o suporte nessas rotas). */
  soDono?: boolean
}

const NAV: NavItem[] = [
  { label: 'Dashboard', to: '/superadmin', end: true, icon: <LayoutDashboard size={18} />, group: 'Geral' },
  { label: 'Empresas', to: '/superadmin/empresas', icon: <Building2 size={18} />, group: 'Gestão' },
  { label: 'Planos', to: '/superadmin/planos', icon: <Package size={18} />, group: 'Gestão', soDono: true },
  { label: 'Faturas', to: '/superadmin/faturas', icon: <Receipt size={18} />, group: 'Gestão', soDono: true },
  { label: 'Cidades', to: '/superadmin/cidades', icon: <MapPin size={18} />, group: 'Gestão', soDono: true },
  { label: 'Migração', to: '/superadmin/migracoes', icon: <DatabaseZap size={18} />, group: 'Gestão', soDono: true },
  { label: 'Operadores', to: '/superadmin/operadores', icon: <UserCog size={18} />, group: 'Segurança', soDono: true },
  { label: 'Auditoria', to: '/superadmin/auditoria', icon: <ScrollText size={18} />, group: 'Segurança' },
]

const ORDEM_GRUPOS = ['Geral', 'Gestão', 'Segurança']

export function SaLayout({ children }: { children: ReactNode }) {
  const { admin, logout } = useSaAuth()
  const navigate = useNavigate()
  const userKey = `sa.${admin?.id ?? 'anon'}`
  const [open, setOpen] = usePreference(`erpnovo.ui.sidebar.${userKey}`, true)
  const [mobileOpen, setMobileOpen] = useState(false)
  const { dark, toggleDark } = useTheme()
  const [compact, setCompact] = usePreference(`erpnovo.ui.compact.${userKey}`, false)
  const [recolhidos, setRecolhidos] = usePreference<Record<string, boolean>>(`erpnovo.ui.groups.${userKey}`, {})


  const toggleGrupo = (g: string) => setRecolhidos((r) => ({ ...r, [g]: !r[g] }))

  const expandida = open || mobileOpen
  const nav = NAV.filter((i) => !i.soDono || ehDono(admin))
  const presentes = Array.from(new Set(nav.map((i) => i.group)))
  const grupos = [
    ...ORDEM_GRUPOS.filter((g) => presentes.includes(g)),
    ...presentes.filter((g) => !ORDEM_GRUPOS.includes(g)),
  ]
  const iniciais = (admin?.nome ?? '?').split(' ').map((s) => s[0]).slice(0, 2).join('').toUpperCase()

  async function sair() {
    await logout()
    navigate('/superadmin/login', { replace: true })
  }

  return (
    <div data-density={compact ? "compact" : "comfortable"} className="flex h-full min-h-screen">
      <a href="#conteudo-principal" className="sr-only focus:not-sr-only focus:absolute focus:z-[100] focus:rounded focus:bg-card focus:p-3">Ir para o conteúdo</a>
      <ResponsiveSidebar open={mobileOpen} onOpenChange={setMobileOpen} expanded={open}>
        <div className={cn("flex h-16 shrink-0 items-center gap-2.5", expandida ? "px-4" : "justify-center px-0")}>
          <div className="grid size-9 shrink-0 place-items-center rounded-lg bg-sidebar-accent text-white shadow-md shadow-black/30">
            <ShieldCheck size={20} strokeWidth={2.2} />
          </div>
          {expandida && (
            <div className="leading-tight">
              <span className="font-bold tracking-wide text-lg text-white">{NOME_DA_PLATAFORMA}</span>
              <p className="text-[11px] uppercase tracking-wider text-sidebar-foreground/50">SuperAdmin</p>
            </div>
          )}
        </div>

        {expandida && <ModuleFinder items={nav} userKey={userKey} onNavigate={() => setMobileOpen(false)} />}
        <nav aria-label="Módulos" className={cn('flex-1 overflow-y-auto pb-4', expandida ? 'px-2 pt-2' : 'px-2 pt-3')}>
          {grupos.map((g, gi) => {
            const colapsado = expandida && recolhidos[g]
            return (
              <div key={g} className={cn(gi > 0 && (expandida ? 'mt-6' : 'mt-4 border-t border-white/10 pt-4'))}>
                {expandida && (
                  <button
                    type="button"
                    onClick={() => toggleGrupo(g)}
                    aria-expanded={!colapsado}
                    className="mb-1 flex w-full items-center gap-1.5 rounded px-3 py-1 text-[10px] font-semibold uppercase tracking-[0.12em] text-sidebar-foreground/80 transition-colors hover:text-sidebar-foreground"
                  >
                    <ChevronDown size={12} className={cn('shrink-0 transition-transform duration-200', colapsado && '-rotate-90')} />
                    <span className="truncate">{g}</span>
                  </button>
                )}
                <div className={cn('flex flex-col', expandida ? 'gap-0.5' : 'gap-1')}>
                {!colapsado && nav.filter((i) => i.group === g).map((i) => {
                  const link = (
                    <NavLink
                      key={i.to}
                      to={i.to}
                      end={i.end}
                      onClick={() => setMobileOpen(false)}
                      className={({ isActive }) =>
                        cn(
                          // Mesma anatomia do ERP (ver AppShell): barra lime
                          // ancorada na borda, caixa fixa do ícone, altura h-9.
                          // O selo Plataforma segue distinguindo a sessão.
                          'group relative flex h-9 items-center rounded-md text-[13px] outline-none transition-colors',
                          'focus-visible:ring-2 focus-visible:ring-destaque focus-visible:ring-offset-2 focus-visible:ring-offset-sidebar',
                          expandida ? 'gap-2.5 px-3' : 'justify-center px-0',
                          isActive
                            ? 'bg-white/[0.11] font-semibold text-white'
                            : 'text-sidebar-foreground hover:bg-white/[0.055] hover:text-white',
                        )
                      }
                    >
                      {({ isActive }) => (
                        <>
                          {isActive && <span aria-hidden className="absolute -left-2 top-1/2 h-5 w-[3px] -translate-y-1/2 rounded-r-full bg-destaque" />}
                          <span className={cn('grid size-[18px] shrink-0 place-items-center transition-colors', isActive ? 'text-destaque' : 'text-current')}>
                            {i.icon}
                          </span>
                          {expandida && <span className="truncate">{i.label}</span>}
                        </>
                      )}
                    </NavLink>
                  )
                  return expandida ? link : <Tooltip key={i.to} label={i.label}>{link}</Tooltip>
                })}
                </div>
              </div>
            )
          })}
        </nav>
      </ResponsiveSidebar>

      {/* Conteúdo */}
      <div className="flex-1 flex flex-col min-w-0">
        {/* Topbar — mesma do ERP, com selo de contexto de plataforma */}
        <header className="h-16 shrink-0 bg-card border-b border-border flex items-center justify-between px-3 sm:px-4">
          <div className="flex items-center gap-2 sm:gap-3 min-w-0">
            <Button variant="ghost" size="icon" className="md:hidden" onClick={() => setMobileOpen((v) => !v)} id="abrir-menu" aria-expanded={mobileOpen} aria-label="Abrir menu">
              <MenuIcon size={18} />
            </Button>
            <Button variant="ghost" size="icon" className="hidden md:inline-flex" onClick={() => setOpen((v) => !v)} aria-label="Recolher menu">
              {open ? <ChevronLeft size={18} /> : <MenuIcon size={18} />}
            </Button>
            <Badge variant="outline" className="gap-1.5">
              <ShieldCheck size={13} /> Plataforma
            </Badge>
          </div>
          <div className="flex items-center gap-2">
            <Button variant="ghost" size="icon" onClick={toggleDark} aria-label={dark ? "Ativar tema claro" : "Ativar tema escuro"}>
              {dark ? <Sun size={18} /> : <Moon size={18} />}
            </Button>
            <DropdownMenu>
              <DropdownMenuTrigger asChild>
                <button className="flex items-center gap-2.5 rounded-md px-2 py-1.5 hover:bg-secondary transition-colors">
                  <div className="grid size-9 place-items-center rounded-full bg-primary text-primary-foreground text-sm font-semibold">{iniciais}</div>
                  <div className="text-right leading-tight hidden sm:block">
                    <p className="text-sm font-medium">{admin?.nome}</p>
                    <p className="text-xs text-muted-foreground">Administrador da plataforma</p>
                  </div>
                </button>
              </DropdownMenuTrigger>
              <DropdownMenuContent align="end" className="w-56">
                <DropdownMenuLabel>{admin?.email}</DropdownMenuLabel>
                <DropdownMenuSeparator />
                <DropdownMenuItem onClick={() => setCompact((value) => !value)}>{compact ? 'Usar tabelas confortáveis' : 'Usar tabelas compactas'}</DropdownMenuItem>
                <DropdownMenuItem destructive onClick={sair}>
                  <LogOut /> Sair
                </DropdownMenuItem>
              </DropdownMenuContent>
            </DropdownMenu>
          </div>
        </header>

        <main id="conteudo-principal" tabIndex={-1} className="flex-1 overflow-auto">
          <div className="mx-auto max-w-6xl px-4 sm:px-6 py-6"><RouteTrail items={nav} home="/superadmin" />{children}</div>
        </main>
      </div>
    </div>
  )
}
