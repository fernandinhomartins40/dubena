import React, { useEffect } from "react"
import Button from "@/components/atoms/button"
import UserService from "@/services/user.service"
import { colors, defaultStyles, screenPadding } from "@/styles/theme"
import { useQuery } from "@tanstack/react-query"
import { useLocalSearchParams, useRouter } from "expo-router"
import { ActivityIndicator, Linking, ScrollView, StyleSheet, Text, View } from "react-native"
import useAppStore from "@/store/appStore"
import { useSafeAreaInsets } from "react-native-safe-area-context"
import { APP } from "@/constants/app"
import { aceitar, paragrafos, termosPendentes } from "@/helpers/termos"

/**
 * Termos do app (PIE P2-B-07, marketplace).
 *
 * Mostra o termo da PLATAFORMA e o da REVENDA escolhida, servidos pelo ERP.
 * "Aceitar" só existe com os dois textos carregados — antes a tela aceitava
 * mesmo com a busca falhando, sobre um texto vazio de outra empresa.
 *
 * No fluxo de entrada (login → aqui → sms), se o aparelho já aceitou as versões
 * vigentes desta revenda, segue direto. Trocar de revenda ou a revenda mudar o
 * texto traz a tela de volta. Com `?leitura=1` (Perfil → Privacidade e termos)
 * só exibe.
 */
const Policies = () => {
    const insets = useSafeAreaInsets()
    const router = useRouter()
    const { leitura } = useLocalSearchParams<{ leitura?: string }>()
    const somenteLeitura = leitura === "1"
    const { config, setConfig, empresaAtiva } = useAppStore()
    const empresaId = empresaAtiva?.id ?? APP.empresa_id

    const { data: termos, isLoading, isError, refetch } = useQuery({
        queryKey: ["termos", empresaId],
        queryFn: () => UserService.GetTermos(empresaId),
        retry: 1,
    })

    useEffect(() => {
        if (!somenteLeitura && termos && !termosPendentes(termos, config.termosAceitos)) {
            router.replace("/sms")
        }
    }, [termos, somenteLeitura])

    const handleOnPress = () => {
        if (!termos) return
        setConfig({ ...config, termosAceitos: aceitar(termos, config.termosAceitos) })
        router.replace("/sms")
    }

    const blocos = termos ? [termos.plataforma, ...(termos.revenda ? [termos.revenda] : [])] : []

    return (
        <View style={defaultStyles.container}>
            <ScrollView
                style={[styles.container, defaultStyles.androidPadding, { marginBottom: insets.bottom }]}
            >
                {isLoading && (
                    <View style={styles.centro}>
                        <ActivityIndicator size="large" color={colors.primary} />
                        <Text style={styles.aviso}>Carregando os termos…</Text>
                    </View>
                )}

                {isError && (
                    <View style={styles.centro} accessibilityLiveRegion="polite">
                        <Text style={styles.aviso}>
                            Não foi possível carregar os termos. Verifique sua conexão: sem lê-los não dá para
                            continuar.
                        </Text>
                        <Button title="Tentar novamente" onPress={() => refetch()} />
                    </View>
                )}

                {blocos.map((b) => (
                    <React.Fragment key={b.versao}>
                        <Text style={styles.header} accessibilityRole="header">
                            {b.titulo}
                        </Text>
                        {"nome" in b && <Text style={styles.subtitulo}>{b.nome}</Text>}
                        {paragrafos(b.texto).map((p, idx) => (
                            <Text key={`${b.versao}_${idx}`} style={styles.content}>
                                {p}
                            </Text>
                        ))}
                    </React.Fragment>
                ))}

                {termos && (
                    <Text
                        style={styles.link}
                        accessibilityRole="link"
                        onPress={() => Linking.openURL(termos.plataforma.url_privacidade)}
                    >
                        Política de privacidade completa
                    </Text>
                )}

                <View style={styles.button}>
                    {somenteLeitura ? (
                        <Button title="Fechar" onPress={() => router.back()} />
                    ) : (
                        // Bloqueado até os DOIS textos chegarem (P2-B-07).
                        <Button title="Aceitar" onPress={handleOnPress} disabled={!termos} />
                    )}
                </View>
            </ScrollView>
        </View>
    )
}

const styles = StyleSheet.create({
    container: {
        flex: 1,
        paddingHorizontal: screenPadding.horizontal,
    },
    centro: {
        paddingTop: 40,
        gap: 14,
        alignItems: "center",
    },
    aviso: {
        fontSize: 16,
        color: colors.textMuted,
        textAlign: "center",
    },
    header: {
        fontSize: 24,
        fontWeight: "bold",
        paddingTop: 16,
    },
    subtitulo: {
        fontSize: 16,
        color: colors.textMuted,
        paddingBottom: 4,
    },
    content: {
        fontSize: 17,
        textAlign: "justify",
        paddingTop: 8,
    },
    link: {
        fontSize: 16,
        // Texto, não a cor da marca: laranja sobre branco dá 3:1 (abaixo do AA).
        color: colors.text,
        fontWeight: "600",
        paddingTop: 16,
        textDecorationLine: "underline",
    },
    button: {
        paddingTop: 10,
        paddingBottom: 50,
    },
})

export default Policies
