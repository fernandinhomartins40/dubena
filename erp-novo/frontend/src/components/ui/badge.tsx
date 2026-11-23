import { type HTMLAttributes } from 'react'
import { cva, type VariantProps } from 'class-variance-authority'
import { cn } from '@/lib/cn'

const badgeVariants = cva(
  'inline-flex items-center rounded-full border px-2.5 py-0.5 text-xs font-medium transition-colors',
  {
    variants: {
      variant: {
        default: 'border-transparent bg-primary/10 text-marcaTexto',
        secondary: 'border-transparent bg-secondary text-secondary-foreground',
        success: 'border-transparent bg-success/15 text-success',
        // dark:*: no escuro a faixa translúcida fica escura, e o texto escuro (ou o
        // vermelho do botão) caía para 1,8:1 e 3,3:1 no axe (D3). Lá o texto é a
        // própria cor clareada: red-400 ~5,7:1 e o lime ~8:1 sobre o cartão.
        destructive: 'border-transparent bg-destructive/10 text-destructive dark:text-red-400',
        warning: 'border-transparent bg-destaque/20 text-destaque-foreground dark:text-destaque',
        outline: 'text-foreground',
      },
    },
    defaultVariants: { variant: 'default' },
  },
)

export function Badge({ className, variant, ...props }: HTMLAttributes<HTMLSpanElement> & VariantProps<typeof badgeVariants>) {
  return <span className={cn(badgeVariants({ variant }), className)} {...props} />
}
