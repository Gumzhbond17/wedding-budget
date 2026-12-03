/*
 * Glassmorphism: main.css makes the --ui-bg* tokens translucent; these slot classes add the
 * backdrop blur (and a soft shadow) that keeps text on those surfaces readable. Only
 * surfaces that float over other content get the blur: putting it on every input and
 * button too would stack dozens of filters per page for no visible gain, and
 * backdrop-filter is one of the more expensive things a browser paints.
 *
 * App config slot classes are appended after Nuxt UI's own and merged with tailwind-merge,
 * so backdrop-blur-xl here replaces the header's stock backdrop-blur-sm.
 */
const glass = 'backdrop-blur-xl backdrop-saturate-150 shadow-(--glass-shadow)'

export default defineAppConfig({
  ui: {
    colors: {
      primary: 'green',
      neutral: 'slate'
    },
    card: { slots: { root: glass } },
    header: { slots: { root: 'backdrop-blur-xl backdrop-saturate-150' } },
    modal: { slots: { content: glass, overlay: 'backdrop-blur-sm' } },
    slideover: { slots: { content: glass, overlay: 'backdrop-blur-sm' } },
    drawer: { slots: { content: glass, overlay: 'backdrop-blur-sm' } },
    popover: { slots: { content: glass } },
    tooltip: { slots: { content: glass } },
    dropdownMenu: { slots: { content: glass } },
    contextMenu: { slots: { content: glass } },
    select: { slots: { content: glass } },
    selectMenu: { slots: { content: glass } },
    inputMenu: { slots: { content: glass } },
    toast: { slots: { root: glass } }
  }
})
