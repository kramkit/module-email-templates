define([], function () {
    'use strict';

    const events = {
        heading: ['Heading', 'H', 'A headline for your message', 30, 16, 'Content'],
        text: ['Paragraph', '¶', 'Write your message here.', 16, 12, 'Content'],
        button: ['Button', '↗', 'Visit the store', 16, 18, 'Content'],
        image: ['Image', '▧', 'Store logo', 140, 12, 'Media'],
        divider: ['Divider', '━', '', 1, 10, 'Layout'],
        spacer: ['Space', '↕', '', 24, 0, 'Layout'],
        native: ['Event details', '◇', '', 16, 16, 'Orders'],
        sales_section: ['Sales details', '◇', '', 16, 16, 'Orders'],
        coupon: ['Coupon offer', '％', 'Your next order offer', 16, 16, 'Merchandising'],
        timeline: ['Order timeline', '⋯', 'Order status', 16, 16, 'Orders'],
        review: ['Product reviews', '☆', 'Share your feedback', 16, 16, 'Merchandising'],
        columns: ['Two equal columns', '◫', 'First column', 16, 14, 'Layout'],
        brand: ['Brand', 'Aa', '[[store.frontend_name]]', 20, 20, 'Content'],
        note: ['Callout', 'i', 'Good to know', 14, 12, 'Content'],
        links: ['Navigation', '↔', 'Shop', 14, 16, 'Customer care'],
        products: ['Products', '⊞', 'You might also like', 16, 16, 'Merchandising']
    };

    function columns(base, widths, content, options = {}) {
        return base('columns', {
            text: '', secondary: '', padding: 8,
            columns: widths.map((width, index) => ({width, blocks: content[index] || []})),
            ...options
        });
    }

    const layout = (base, widths) => columns(base, widths, widths.map((_, index) => [
        base('text', {text: ['First column', 'Second column', 'Third column', 'Fourth column'][index]})
    ]));
    const label = (base, text, secondary, overrides = {}) => base('note', {text, secondary, ...overrides});
    const message = (base, text, secondary, overrides = {}) => base('brand', {
        text, secondary, align: 'left', size: 18, padding: 12, ...overrides
    });
    const rich = (base, markup) => base('text', {text: '', rich: {text: markup}});
    const image = (base, alt, width) => base('image', {text: alt, size: width, padding: 6});
    const action = (base, text, url = '@store') => base('button', {text, url, padding: 10});
    const imageAndText = (base, reversed) => {
        const media = [image(base, 'Describe your image', 320)];
        const copy = [message(base, 'A story worth sharing', 'Add a short explanation and a useful next step.'),
            action(base, 'Explore the collection')];
        return reversed ? columns(base, [60, 40], [copy, media]) : columns(base, [40, 60], [media, copy]);
    };

    const presets = {
        'columns-wide-left': ['Wide left column', '◫', 'Layout', base => layout(base, [65, 35])],
        'columns-wide-right': ['Wide right column', '◫', 'Layout', base => layout(base, [35, 65])],
        'columns-three': ['Three columns', '▥', 'Layout', base => layout(base, [34, 33, 33])],
        'columns-four': ['Four columns', '▦', 'Layout', base => layout(base, [25, 25, 25, 25])],
        hero: ['Image hero', '▣', 'Media', base => columns(base, [70, 30], [
            [image(base, 'Describe the featured image', 560)],
            [message(base, 'Discover what’s new', 'Introduce your offer in one sentence.'), action(base, 'Explore')]
        ])],
        'image-text': ['Image and text', '◧', 'Media', base => imageAndText(base, false)],
        'text-image': ['Text and image', '◨', 'Media', base => imageAndText(base, true)],
        'qr-image': ['QR image', '▦', 'Media', base => image(base, 'Open the linked page', 144)],
        announcement: ['Announcement', '!', 'Content', base => label(base, 'An update for you', 'Share the details that matter most.')],
        feature: ['Feature highlights', '✦', 'Content', base => columns(base, [34, 33, 33], [
            [message(base, 'Feature one', 'Explain a benefit.')], [message(base, 'Feature two', 'Add a detail.')],
            [message(base, 'Feature three', 'Explain the next step.')]
        ])],
        quote: ['Quote', '“', 'Content', base => rich(base, '<blockquote><em>Add an approved quote here.</em><br/>— Attribution</blockquote>')],
        'sales-summary': ['Order summary', '◇', 'Orders', base => base('sales_section', {section: 'summary'})],
        'sales-billing': ['Billing address', '⌂', 'Orders', base => base('sales_section', {section: 'billing'})],
        shipping: ['Shipping address', '→', 'Orders', base => base('sales_section', {section: 'shipping'})],
        payment: ['Payment information', '▤', 'Orders', base => base('sales_section', {section: 'payment'})],
        'sales-delivery': ['Shipping method', '→', 'Orders', base => base('sales_section', {section: 'delivery'})],
        'sales-items': ['Order items', '⊞', 'Orders', base => base('sales_section', {section: 'items'})],
        'sales-totals': ['Order totals', '∑', 'Orders', base => base('sales_section', {section: 'totals'})],
        'order-timeline': ['Order timeline', '⋯', 'Orders', base => base('timeline')],
        returns: ['Returns and exchanges', '↶', 'Orders', base => message(base, 'Need to make a return?', 'Check our returns policy for eligibility and instructions.')],
        collection: ['Pickup instructions', '⌂', 'Orders', base => label(base, 'Picking up your order', 'Add the pickup location, opening hours and what to bring.')],
        'order-help': ['Order help button', '?', 'Orders', base => action(base, 'View your orders', '@account')],
        'delivery-note': ['Delivery checklist', '✓', 'Orders', base => rich(base,
            '<p><b>Before delivery</b></p><ul><li>Check your delivery address.</li><li>Tell us about any access instructions.</li></ul>')],
        help: ['Help center button', '?', 'Customer care', base => action(base, 'Visit the help center')],
        contact: ['Contact information', '☎', 'Customer care', base => message(base,
            'Contact our team', 'Add your support email, phone number and hours.')],
        social: ['Social links', '↗', 'Customer care', base => columns(base, [34, 33, 33], [
            [action(base, 'Instagram')], [action(base, 'Facebook')], [action(base, 'YouTube')]
        ])],
        legal: ['Legal footer', '§', 'Customer care', base => message(base,
            '[[store.frontend_name]]', 'Add your registered address and relevant policy links.', {size: 14, align: 'center'})],
        preferences: ['Account preferences', '≡', 'Customer care', base => action(base, 'Manage preferences', '@account')],
        faq: ['Frequently asked question', '?', 'Customer care', base => rich(base,
            '<p><strong>How can I check my order?</strong></p><p>Open <a href="@account">your account</a> to review the order details.</p>')],
        hours: ['Store hours', '◷', 'Customer care', base => message(base, 'When we’re open', 'Add your business hours and time zone.')],
        upsell: ['Up-sells from order', '↗', 'Merchandising', base => base('products', {text: 'Upgrade your choice', relation: 'order_upsell'})],
        crosssell: ['Cross-sells from order', '⊕', 'Merchandising', base => base('products', {text: 'Complete your set', relation: 'order_crosssell'})],
        recommendations: ['Related products from order', '⊞', 'Merchandising', base => base('products', {text: 'Recommended for you', relation: 'order_related'})],
        reviews: ['Review request', '☆', 'Merchandising', base => base('review', {review_mode: 'request'})],
        rating: ['Review excerpt', '★', 'Merchandising', base => base('review', {text: 'From a customer', review_mode: 'excerpt'})],
        tracking: ['Track shipment button', '→', 'Orders', base => action(base, 'Track your shipment', '@tracking')]
    };

    for (const [key, [title, icon, group]] of Object.entries(presets)) {
        events[key] = [title, icon, '', 16, 12, group];
    }

    function create(type, base) {
        if (type === 'columns') return layout(base, [50, 50]);
        if (type === 'sales_section') return base(type, {section: 'items'});
        if (type === 'coupon') return base(type, {rule_id: 0});
        if (type === 'review') return base(type, {review_mode: 'request'});
        return presets[type] ? presets[type][3](base) : base(type);
    }

    return {events, create};
});
