// The sortablejs package ships no types. Only the options used by the dashboard are described.
declare module 'sortablejs' {
  interface SortableEvent {
    item: HTMLElement
    from: HTMLElement
    oldIndex: number | undefined
    newIndex: number | undefined
  }

  interface SortableOptions {
    animation?: number
    handle?: string
    ghostClass?: string
    chosenClass?: string
    dragClass?: string
    delay?: number
    delayOnTouchOnly?: boolean
    touchStartThreshold?: number
    fallbackTolerance?: number
    onEnd?: (evt: SortableEvent) => void
  }

  interface SortableInstance {
    destroy: () => void
  }

  const Sortable: {
    create(el: HTMLElement, options?: SortableOptions): SortableInstance
  }

  export default Sortable
}
