declare module 'react-grid-layout' {
  import * as React from 'react';

  export interface Layout {
    i: string;
    x: number;
    y: number;
    w: number;
    h: number;
    minW?: number;
    minH?: number;
    maxW?: number;
    maxH?: number;
    static?: boolean;
    isDraggable?: boolean;
    isResizable?: boolean;
  }

  export type Layouts = { [breakpoint: string]: Layout[] };

  export interface ResponsiveProps {
    className?: string;
    style?: React.CSSProperties;
    layouts?: Layouts;
    breakpoints?: { [breakpoint: string]: number };
    cols?: { [breakpoint: string]: number };
    rowHeight?: number;
    margin?: [number, number];
    containerPadding?: [number, number];
    onLayoutChange?: (currentLayout: Layout[], allLayouts: Layouts) => void;
    draggableHandle?: string;
    isResizable?: boolean;
    isDraggable?: boolean;
    resizeHandles?: string[];
    compactType?: 'vertical' | 'horizontal' | null;
    children?: React.ReactNode;
  }

  export interface WidthProviderProps {
    measureBeforeMount?: boolean;
  }

  export function WidthProvider<P>(
    component: React.ComponentType<P>,
  ): React.ComponentType<P & WidthProviderProps>;

  export const Responsive: React.ComponentType<ResponsiveProps>;

  const ReactGridLayout: React.ComponentType<{
    className?: string;
    layout?: Layout[];
    cols?: number;
    rowHeight?: number;
    width?: number;
    children?: React.ReactNode;
    [key: string]: unknown;
  }>;
  export default ReactGridLayout;
}
