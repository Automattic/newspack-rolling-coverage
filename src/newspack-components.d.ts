declare module 'newspack-components/dist/esm/page' {
	import type { ComponentType, ReactNode } from 'react';

	const Page: ComponentType< {
		breadcrumbItems: { label: string; url?: string; count?: number }[];
		tabbedNavigation?: ReactNode;
		badges?: ReactNode;
		subTitle?: ReactNode;
		actions?: ReactNode;
		className?: string;
		children?: ReactNode;
	} >;
	export default Page;
}

declare module 'newspack-components/dist/esm/dataviews' {
	import type { ComponentProps, JSX } from 'react';
	import type { DataViews as BaseDataViews } from '@wordpress/dataviews/wp';

	type Props< Item > = ComponentProps< typeof BaseDataViews< Item > > & {
		className?: string;
		inlineFilters?: boolean;
		viewOptions?: boolean;
		countLabel?: ( count: number, formattedCount: string ) => string;
		fitColumns?: string[];
	};

	const DataViews: ( < Item >( props: Props< Item > ) => JSX.Element ) & {
		Footer: () => JSX.Element;
	};
	export default DataViews;
}

declare module 'newspack-components/dist/esm/dataviews/format-date' {
	type DateValue = string | number | Date | null | undefined;

	export function formatSiteDateTime( value: DateValue ): string;
}

declare module 'newspack-components/dist/esm/cell-list' {
	import type { ComponentType, ReactNode } from 'react';

	const CellList: ComponentType< {
		children?: ReactNode;
		limit?: number;
		defaultExpanded?: boolean;
		onToggle?: ( isExpanded: boolean ) => void;
	} >;
	export default CellList;
}

declare module 'newspack-components/dist/esm/status-badge' {
	import type { ComponentType, ReactNode } from 'react';
	import type { StatusName } from './admin/types';

	const StatusBadge: ComponentType< {
		status: StatusName;
		tone?: 'success' | 'info' | 'warning' | 'error' | 'neutral';
		className?: string;
		children?: ReactNode;
	} >;
	export default StatusBadge;
}

declare module 'newspack-components/dist/esm/status-indicator' {
	import type { ComponentType, ReactNode } from 'react';
	import type { StatusName } from './admin/types';

	const StatusIndicator: ComponentType< {
		status?: StatusName;
		tone?: 'success' | 'info' | 'warning' | 'error' | 'neutral';
		icon?: JSX.Element;
		className?: string;
		children?: ReactNode;
	} >;
	export default StatusIndicator;
}

declare module 'newspack-components/dist/esm/drawer' {
	import type { ComponentType, ReactNode } from 'react';

	type Slot = ComponentType< { className?: string; children?: ReactNode } >;

	const Drawer: {
		Root: ComponentType< {
			isOpen: boolean;
			onRequestClose: () => void;
			isDirty?: boolean;
			size?: 'small' | 'medium' | 'large' | 'x-large' | 'full';
			className?: string;
			children?: ReactNode;
		} >;
		Header: Slot;
		Title: Slot;
		CloseIcon: ComponentType< { label?: string } >;
		Content: ComponentType< {
			gap?: number;
			padding?: number;
			className?: string;
			children?: ReactNode;
		} >;
		Divider: ComponentType;
		Footer: Slot;
		Action: ComponentType< {
			variant?: 'primary' | 'secondary' | 'tertiary';
			closes?: boolean;
			onClick?: () => void;
			isBusy?: boolean;
			disabled?: boolean;
			children?: ReactNode;
		} >;
	};
	export { Drawer };
}

declare module 'newspack-components/dist/esm/modal' {
	import type { ComponentType } from 'react';
	import type { Modal as BaseModal } from '@wordpress/components';

	const Modal: ComponentType<
		React.ComponentProps< typeof BaseModal > & {
			size?: 'small' | 'medium' | 'large' | 'x-large' | 'full';
			hideTitle?: boolean;
		}
	>;
	export default Modal;
}

declare module 'newspack-components/dist/esm/tabbed-navigation' {
	import type { ComponentType } from 'react';

	const TabbedNavigation: ComponentType< {
		items: { label: string; href: string; selected?: boolean }[];
		className?: string;
	} >;
	export default TabbedNavigation;
}

declare module 'newspack-icons' {
	import type { JSX } from 'react';

	export const newspack: JSX.Element;
	export const ai: JSX.Element;
}

declare module 'newspack-colors' {
	const colors: Record< string, string >;
	export default colors;
}

declare module 'newspack-components/dist/esm/divider' {
	import type { ComponentType, HTMLAttributes } from 'react';

	const Divider: ComponentType<
		HTMLAttributes< HTMLHRElement > & {
			alignment?: string;
			marginBottom?: number | string;
			marginTop?: number | string;
			variant?: 'default' | 'primary' | 'secondary' | 'tertiary';
		}
	>;
	export default Divider;
}

declare module 'newspack-components/dist/esm/split-section' {
	import type { ComponentType, HTMLAttributes, ReactNode } from 'react';

	type DivProps = Omit< HTMLAttributes< HTMLDivElement >, 'title' >;

	const SplitSection: {
		Root: ComponentType< DivProps >;
		Header: ComponentType<
			DivProps & {
				title: string;
				description?: ReactNode;
				heading?: 2 | 3 | 4 | 5 | 6;
				backNav?: string;
			}
		>;
		Content: ComponentType< DivProps >;
	};
	export { SplitSection };
	export default SplitSection;
}

declare module 'newspack-components/dist/esm/hooks/use-unsaved-changes-dialog' {
	import type { JSX } from 'react';

	function useUnsavedChangesDialog( options: { when: boolean } ): {
		confirmDialog: JSX.Element;
		requestConfirm: ( callback: () => void ) => void;
		cancelConfirm: () => void;
		allowNextUnload: () => void;
	};
	export default useUnsavedChangesDialog;
}

declare module 'newspack-components/dist/esm/hooks/use-confirm-dialog' {
	import type { JSX, ReactNode } from 'react';

	function useConfirmDialog( options: {
		when?: boolean;
		message: ReactNode;
		title?: string;
		confirmButtonText?: string;
		cancelButtonText?: string;
		isDestructive?: boolean;
		hideTitle?: boolean;
		size?: 'small' | 'medium' | 'large' | 'x-large' | 'full';
		className?: string;
		focusOnMount?: boolean | 'firstElement' | 'firstContentElement';
	} ): {
		confirmDialog: JSX.Element;
		requestConfirm: ( callback: () => void ) => void;
		cancelConfirm: () => void;
	};
	export default useConfirmDialog;
}
