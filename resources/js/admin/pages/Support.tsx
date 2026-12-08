import { useEffect, useRef, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { ExternalIcon } from '../components/ExternalIcon';

const DOCS_URL = 'https://cart-rebound.com/docs';
const SUPPORT_EMAIL = 'support@cart-rebound.com';

interface DocLink {
	slug: string;
	label: string;
}

interface DocGroup {
	title: string;
	links: DocLink[];
}

const groups: DocGroup[] = [
	{
		title: __('Get started', 'cart-rebound'),
		links: [
			{ slug: 'quick-start', label: __('Quick start', 'cart-rebound') },
			{ slug: 'installation', label: __('Installation', 'cart-rebound') },
			{
				slug: 'troubleshooting',
				label: __('Troubleshooting', 'cart-rebound'),
			},
		],
	},
	{
		title: __('Recovery', 'cart-rebound'),
		links: [
			{
				slug: 'cart-statuses',
				label: __('Cart statuses', 'cart-rebound'),
			},
			{
				slug: 'recovery-links',
				label: __('Recovery links', 'cart-rebound'),
			},
			{
				slug: 'email-templates',
				label: __('Email templates', 'cart-rebound'),
			},
			{ slug: 'merge-tags', label: __('Merge tags', 'cart-rebound') },
			{ slug: 'coupons', label: __('Coupons', 'cart-rebound') },
			{
				slug: 'email-delivery',
				label: __('Email delivery and SMTP', 'cart-rebound'),
			},
		],
	},
	{
		title: __('Reports and data', 'cart-rebound'),
		links: [
			{
				slug: 'dashboard',
				label: __('Dashboard and reports', 'cart-rebound'),
			},
			{ slug: 'manage-carts', label: __('Manage carts', 'cart-rebound') },
			{ slug: 'activity-log', label: __('Activity log', 'cart-rebound') },
			{
				slug: 'attribution',
				label: __('Revenue attribution', 'cart-rebound'),
			},
			{
				slug: 'privacy-and-data',
				label: __('Privacy and data', 'cart-rebound'),
			},
			{
				slug: 'settings',
				label: __('Settings reference', 'cart-rebound'),
			},
		],
	},
	{
		title: __('Developers', 'cart-rebound'),
		links: [
			{
				slug: 'developers/hooks',
				label: __('Actions and filters', 'cart-rebound'),
			},
			{
				slug: 'developers/rest-api',
				label: __('REST API reference', 'cart-rebound'),
			},
		],
	},
];

const env = window.CartRebound?.environment;

const versions: Array<[string, string]> = [
	[__('Cart Rebound', 'cart-rebound'), env?.plugin ?? ''],
	[__('WooCommerce', 'cart-rebound'), env?.woocommerce ?? ''],
	[__('WordPress', 'cart-rebound'), env?.wordpress ?? ''],
	[__('PHP', 'cart-rebound'), env?.php ?? ''],
];

const knownVersions = versions.filter(([, version]) => version !== '');

const mailtoHref = (): string => {
	const lines = [
		__('What happened:', 'cart-rebound'),
		'',
		'',
		__('What you expected:', 'cart-rebound'),
		'',
		'',
		__('Steps to repeat it:', 'cart-rebound'),
		'',
		'',
		'---',
		...knownVersions.map(([name, version]) => `${name} ${version}`),
		...(env?.site ? [env.site] : []),
	];
	const params = [
		`subject=${encodeURIComponent(__('Cart Rebound support', 'cart-rebound'))}`,
		`body=${encodeURIComponent(lines.join('\n'))}`,
	];

	return `mailto:${SUPPORT_EMAIL}?${params.join('&')}`;
};

const NewTab = () => (
	<span className="cr-sr-only">
		{__('(opens in a new tab)', 'cart-rebound')}
	</span>
);

const useCopy = () => {
	const [copied, setCopied] = useState(false);
	const timer = useRef(0);

	useEffect(() => () => window.clearTimeout(timer.current), []);

	const copy = (text: string) => {
		if (!navigator.clipboard) {
			return;
		}

		navigator.clipboard.writeText(text).then(
			() => {
				setCopied(true);
				window.clearTimeout(timer.current);
				timer.current = window.setTimeout(() => setCopied(false), 2000);
			},
			() => setCopied(false)
		);
	};

	return { copied, copy, canCopy: Boolean(navigator.clipboard) };
};

export const Support = () => {
	const { copied, copy, canCopy } = useCopy();

	return (
		<div className="cr-help">
			<section
				className="cr-card cr-section"
				aria-labelledby="cr-docs-title"
			>
				<div className="cr-help__head">
					<div>
						<h2 id="cr-docs-title" className="cr-section__title">
							{__('Documentation', 'cart-rebound')}
						</h2>
						<p className="cr-section__desc">
							{__(
								'How each screen works, from the first recovery email to the REST API.',
								'cart-rebound'
							)}
						</p>
					</div>
					<a
						className="cr-btn is-ghost"
						href={DOCS_URL}
						target="_blank"
						rel="noopener noreferrer"
					>
						{__('Open the docs', 'cart-rebound')}
						<ExternalIcon />
						<NewTab />
					</a>
				</div>

				<div className="cr-help__groups">
					{groups.map((group) => (
						<div key={group.title} className="cr-help__group">
							<h3 className="cr-help__grouptitle">
								{group.title}
							</h3>
							<ul className="cr-help__links">
								{group.links.map((link) => (
									<li key={link.slug}>
										<a
											className="cr-help__link"
											href={`${DOCS_URL}/${link.slug}`}
											target="_blank"
											rel="noopener noreferrer"
										>
											{link.label}
											<NewTab />
										</a>
									</li>
								))}
							</ul>
						</div>
					))}
				</div>
			</section>

			<section
				className="cr-card cr-section cr-help__support"
				aria-labelledby="cr-support-title"
			>
				<h2 id="cr-support-title" className="cr-section__title">
					{__('Email support', 'cart-rebound')}
				</h2>
				<p className="cr-section__desc">
					{__(
						'Tell us what happened, what you expected and the steps to repeat it. The email opens with your versions filled in.',
						'cart-rebound'
					)}
				</p>

				<div className="cr-help__address">
					<a href={`mailto:${SUPPORT_EMAIL}`}>{SUPPORT_EMAIL}</a>
					{canCopy && (
						<button
							type="button"
							className="cr-btn is-ghost is-sm"
							onClick={() => copy(SUPPORT_EMAIL)}
						>
							{copied
								? __('Copied', 'cart-rebound')
								: __('Copy address', 'cart-rebound')}
						</button>
					)}
					<span className="cr-sr-only" aria-live="polite">
						{copied
							? sprintf(
									/* translators: %s: support email address. */
									__(
										'%s copied to the clipboard.',
										'cart-rebound'
									),
									SUPPORT_EMAIL
								)
							: ''}
					</span>
				</div>

				{knownVersions.length > 0 && (
					<dl className="cr-help__env">
						{knownVersions.map(([name, version]) => (
							<div key={name}>
								<dt>{name}</dt>
								<dd>{version}</dd>
							</div>
						))}
					</dl>
				)}

				<a className="cr-btn is-primary" href={mailtoHref()}>
					{__('Write to support', 'cart-rebound')}
				</a>
			</section>
		</div>
	);
};
