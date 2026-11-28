(() => {
  'use strict';
  const el = wp.element.createElement;
  const names = { contact: 'CloudCRM Kontakt', catalog: 'CloudCRM Produkte & Leistungen', quote: 'CloudCRM Angebotsanfrage', shop: 'CloudCRM Shop' };
  Object.entries(names).forEach(([module, title]) => {
    const name = 'cloudcrm-connect/' + module;
    wp.blocks.registerBlockType(name, { apiVersion: 3, title, category: 'widgets', icon: 'cloud', description: 'Serverseitige Darstellung mit CloudCRM Connect von Digitalwerk Oberland.', supports: { html: false, align: ['wide', 'full'] }, edit: () => el(wp.serverSideRender, { block: name }), save: () => null });
  });
})();
