/*!
impleCode Admin scripts v1.0.0 - 2018-12
Adds appropriate scripts to admin settings
(c) 2019 impleCode - https://implecode.com
 */
/* globals ic_register_block */
ic_register_block( 'ic-epc/product-page', ['postId', 'postType'] );
(function (wp) {
 'use strict';
 wp.hooks.addFilter('editor.BlockEdit', 'ic-epc/product-page-layout-link', BlockEdit => function (props) {
  if (props.name !== 'ic-epc/product-page' || !window.icEpcProductLayoutUrl) { return wp.element.createElement(BlockEdit, props); }
  const el = wp.element.createElement, __ = wp.i18n.__;
  return el(wp.element.Fragment, null, el(BlockEdit, props), el(wp.blockEditor.InspectorControls, null, el(wp.components.PanelBody, {title: __('Product Page', 'ecommerce-product-catalog')}, el('p', null, __('Shows the current product. Products using the block layout show their layout here.', 'ecommerce-product-catalog')), el(wp.components.ExternalLink, {href: window.icEpcProductLayoutUrl}, __('Edit product layout', 'ecommerce-product-catalog')))));
 });
})(window.wp);
