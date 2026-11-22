import { Botao, Campo, Cartao, FalhaAoCarregar } from "@/components/ui"
import { COLORS } from "@/constants/app"
import { eSemConexao } from "@/helpers/cacheLocal"
import { quantidadePendente } from "@/helpers/filaOffline"
import { HttpError } from "@/helpers/http"
import { formatarMoeda } from "@/helpers/moeda"
import { pendenciasDoFechamento } from "@/helpers/pagamentoNaEntrega"
import JornadaService from "@/services/jornada.service"
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query"
import { router } from "expo-router"
import { useState } from "react"
import { Alert, ScrollView, StyleSheet, Text, View } from "react-native"
import Toast from "react-native-toast-message"

/**
 * "Fechar o dia" (PIE P2-C-13, decisão do dono 21/11). Antes, "Encerrar" mandava
 * `km_final: null` sem mostrar nada: a entrega esquecida e a diferença de
 * dinheiro só apareciam no caixa, sem trilha. Aqui o entregador vê o que ainda
 * está aberto, o que ficou parado sem sinal no aparelho, o dinheiro que deve ter
 * em mãos por forma (soma das conclusões) e informa o km final.
 *
 * Com pendência, encerrar pede confirmação explícita — e o servidor também
 * recusa sem ela, para quem chegar aqui por outro caminho.
 */
export default function FecharDia() {
    const qc = useQueryClient()
    const consulta = useQuery({ queryKey: ["entregador", "fechamento"], queryFn: JornadaService.Fechamento })
    const d = consulta.data
    const [km, setKm] = useState("")
    const naFila = quantidadePendente()

    const encerrar = useMutation({
        mutationFn: (confirmar: boolean) => JornadaService.Encerrar(km.trim() ? Number(km) : null, confirmar),
        onSuccess: () => {
            qc.invalidateQueries({ queryKey: ["entregador"] })
            Toast.show({ type: "success", text1: "Jornada encerrada." })
            router.replace("/(app)/(tabs)/inicio")
        },
        onError: (e: any) => Toast.show({ type: "error", text1: (e as HttpError).message }),
    })

    const kmInicial = d?.jornada?.km_inicial ?? null
    const kmInvalido = km.trim() !== "" && (!/^\d+$/.test(km.trim()) || (kmInicial !== null && Number(km) < kmInicial))

    const confirmar = () => {
        if (kmInvalido) {
            Toast.show({ type: "error", text1: `Km final inválido${kmInicial !== null ? ` (início: ${kmInicial})` : ""}.` })
            return
        }
        const pendencias = pendenciasDoFechamento(d?.entregas_abertas.length ?? 0, naFila)
        if (pendencias.length === 0) {
            Alert.alert("Encerrar jornada?", "Você deixará de receber novas entregas.", [
                { text: "Não", style: "cancel" },
                { text: "Encerrar", style: "destructive", onPress: () => encerrar.mutate(false) },
            ])
            return
        }
        Alert.alert("Encerrar com pendências?", `${pendencias.join("\n")}\n\nO escritório verá isso no acerto.`, [
            { text: "Voltar", style: "cancel" },
            { text: "Encerrar mesmo assim", style: "destructive", onPress: () => encerrar.mutate(true) },
        ])
    }

    if (consulta.isError && !d) {
        return <FalhaAoCarregar semConexao={eSemConexao(consulta.error)} onTentar={() => consulta.refetch()} />
    }

    return (
        <ScrollView style={{ backgroundColor: COLORS.bg }} contentContainerStyle={{ padding: 16, gap: 12 }} keyboardShouldPersistTaps="handled">
            <Cartao style={{ gap: 6 }}>
                <Text style={s.titulo} accessibilityRole="header">Dinheiro em mãos</Text>
                {(d?.por_forma ?? []).length === 0 ? <Text style={s.sub}>Nenhuma entrega concluída nesta jornada.</Text> : null}
                {(d?.por_forma ?? []).map((f) => (
                    <View key={String(f.condicao_id)} style={s.linha}>
                        <Text style={s.rotulo}>{f.condicao} · {f.entregas} entrega(s)</Text>
                        <Text style={s.valor}>{formatarMoeda(f.em_maos)}</Text>
                    </View>
                ))}
                <View style={[s.linha, s.total]}>
                    <Text style={s.rotuloTotal}>Total</Text>
                    <Text style={s.valorTotal}>{formatarMoeda(d?.total_em_maos ?? 0)}</Text>
                </View>
            </Cartao>

            <Cartao style={{ gap: 6 }}>
                <Text style={s.titulo} accessibilityRole="header">Pendências</Text>
                {(d?.entregas_abertas ?? []).map((p) => (
                    <Text key={p.id} style={s.aviso}>Entrega #{p.id} em aberto — {p.cliente ?? "cliente"} ({formatarMoeda(p.valor_venda)})</Text>
                ))}
                {naFila > 0 ? <Text style={s.aviso}>{naFila} ação(ões) sem sinal, ainda não enviadas.</Text> : null}
                {(d?.entregas_abertas.length ?? 0) === 0 && naFila === 0 ? <Text style={s.sub}>Nada pendente.</Text> : null}
            </Cartao>

            <Cartao>
                <Campo
                    label={`Km final${kmInicial !== null ? ` (início: ${kmInicial})` : ""}`}
                    value={km}
                    onChangeText={setKm}
                    keyboardType="number-pad"
                    placeholder="Odômetro do veículo"
                />
            </Cartao>

            <Botao titulo="Encerrar jornada" onPress={confirmar} carregando={encerrar.isPending} />
        </ScrollView>
    )
}

const s = StyleSheet.create({
    titulo: { fontSize: 15, fontWeight: "800", color: COLORS.text, marginBottom: 4 },
    sub: { color: COLORS.muted },
    linha: { flexDirection: "row", justifyContent: "space-between", alignItems: "center", gap: 8 },
    rotulo: { color: COLORS.text, flex: 1 },
    valor: { color: COLORS.text, fontWeight: "700" },
    total: { borderTopWidth: 1, borderTopColor: COLORS.border, paddingTop: 8, marginTop: 4 },
    rotuloTotal: { color: COLORS.text, fontWeight: "800" },
    valorTotal: { color: COLORS.text, fontWeight: "800", fontSize: 18 },
    aviso: { color: COLORS.danger, fontWeight: "600" },
})
