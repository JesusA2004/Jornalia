import type { VariantProps } from "class-variance-authority"
import { cva } from "class-variance-authority"

export { default as Button } from "./Button.vue"

export const buttonVariants = cva(
  "group/btn relative isolate inline-flex items-center justify-center gap-2 overflow-hidden whitespace-nowrap rounded-lg text-sm font-semibold select-none transition-[transform,box-shadow,background-color,border-color,color] duration-200 ease-[var(--ease-standard)] active:scale-[0.97] active:duration-75 disabled:pointer-events-none disabled:opacity-50 [&_svg]:pointer-events-none [&_svg:not([class*='size-'])]:size-4 shrink-0 [&_svg]:shrink-0 [&_svg]:transition-transform [&_svg]:duration-300 [&_svg]:ease-[var(--ease-emphasized)] outline-none focus-visible:border-ring focus-visible:ring-ring/50 focus-visible:ring-[3px] aria-invalid:ring-destructive/20 dark:aria-invalid:ring-destructive/40 aria-invalid:border-destructive",
  {
    variants: {
      variant: {
        // Tinta con destello cian que cruza el botón y halo al pasar.
        default:
          "btn-sheen bg-primary text-primary-foreground shadow-[inset_0_1px_0_rgb(255_255_255/0.12),0_1px_2px_rgb(0_0_0/0.18)] hover:-translate-y-px hover:shadow-[inset_0_1px_0_rgb(255_255_255/0.12),0_0_0_1px_var(--brand),0_10px_24px_-10px_var(--brand)] hover:[&_svg]:scale-110",
        destructive:
          "btn-sheen bg-destructive text-destructive-foreground hover:-translate-y-px hover:shadow-[0_10px_24px_-10px_var(--danger)] focus-visible:ring-destructive/20 dark:focus-visible:ring-destructive/40",
        // Borde que se enciende en cian con fondo suave.
        outline:
          "border border-border-strong bg-card text-foreground shadow-xs hover:-translate-y-px hover:border-brand hover:bg-brand-soft hover:text-foreground hover:shadow-elev-2 dark:bg-input/30 dark:border-input dark:hover:bg-brand-soft dark:hover:border-brand hover:[&_svg]:text-brand-ink",
        secondary:
          "bg-secondary text-secondary-foreground hover:bg-surface-3 hover:text-foreground hover:[&_svg]:scale-110",
        ghost:
          "text-foreground/80 hover:bg-accent hover:text-accent-foreground dark:hover:bg-accent/60 hover:[&_svg]:scale-110",
        link: "text-brand-ink underline-offset-4 decoration-2 decoration-brand/0 hover:underline hover:decoration-brand dark:text-brand-strong",
      },
      size: {
        "default": "h-9 px-4 py-2 has-[>svg]:px-3",
        "sm": "h-8 rounded-lg gap-1.5 px-3 has-[>svg]:px-2.5",
        "lg": "h-11 rounded-xl px-6 text-[0.9375rem] has-[>svg]:px-4",
        "icon": "size-9",
        "icon-sm": "size-8",
        "icon-lg": "size-10",
      },
    },
    defaultVariants: {
      variant: "default",
      size: "default",
    },
  },
)
export type ButtonVariants = VariantProps<typeof buttonVariants>
