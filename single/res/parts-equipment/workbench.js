const api = '/api/parts_equipment/api.php';
const writeActions = new Set([
  'addPart', 'edit', 'editProduct', 'addProduct', 'editCatalog', 'deleteCatalog',
  'in', 'out', 'use', 'editMove', 'deleteMove', 'deletePart',
  'addDevice', 'editDevice', 'deleteDevice', 'assign', 'return', 'editPartner', 'editPlatform',
  'ship', 'editShip', 'deleteShipment', 'repair', 'editRepair', 'companyReturn',
  'repairDispatch', 'repairStock', 'repairExisting', 'repairSelf', 'finishRepair',
  'deleteRepair', 'deleteCompanyReturn', 'traceFollowup'
]);
const liveShipments = () => data.shipments.filter(row => !row.deleted);
const liveRepairs = () => data.repairs.filter(row => !row.deleted);
const companyReturns = () => data.returns.filter(row => !row.deleted);
const liveOutbound = () => data.moves.filter(row => row.kind === '出库' && !row.deleted);
const lookupRequests = new Map();
const productUploads = new WeakMap();
let refreshing = false;
let saving = false;
let inboundDraft = null;
let toastTimer;
let originPlatform = 'RC';
let connectedPlatforms = ['RC'];

function showAction(action) {
  return account.canWrite || !writeActions.has(action.split(':')[0]);
}

function stockQuantity(value) {
  return Number.isSafeInteger(value) && value >= 0 ? value : 0;
}

function vehicleLabel(row) {
  return [platformLabel(row.vehiclePlatform || row.platform), row.device, row.deviceName].filter(Boolean).join(' · ');
}

function venueLabel(row) {
  if (!row || !row.partner) return '';
  return row.venueId ? platformLabel(row.venuePlatform || 'RC') + ' · ' + row.partner : row.partner;
}

function recordPlatform(row) {
  if (row.kind === '入库') return row.originPlatform || 'RC';
  return row.platform || row.originPlatform || 'RC';
}

function equipmentLabel(id) {
  const registered = device(id);
  return registered ? registered[1] + ' · ' + id : id;
}

function linkedShipments(id) {
  return liveShipments().filter(row => row.stockItems.some(item => item.moveId === id));
}

function linkedRepairs(id) {
  return liveRepairs().filter(row => row.materials.some(item => item.moveId === id));
}

function allocated(row, excludeShipment = '') {
  const shipped = linkedShipments(row.id)
    .filter(shipment => shipment.id !== excludeShipment)
    .flatMap(shipment => shipment.stockItems)
    .filter(item => item.moveId === row.id).reduce((sum, item) => sum + item.qty, 0);
  const repaired = linkedRepairs(row.id).flatMap(repair => repair.materials)
    .filter(item => item.moveId === row.id).reduce((sum, item) => sum + item.qty, 0);
  const used = (row.followups || []).reduce((sum, item) => sum + item.qty, 0);
  return {shipped, repaired, used};
}

function followupRemaining(row) {
  const {repaired, used} = allocated(row);
  return row.qty - repaired - used;
}

function movements(rows, editable = false) {
  const columns = ['日期', '类型', '配件', '数量', '来源 / 去向', '登记后台', '使用平台', '领用人', '用途 / 备注', '流水编号', '关联业务', '操作'];
  return compactRecords(rows.map(row => {
    const stock = part(row.part);
    const related = [...linkedShipments(row.id), ...linkedRepairs(row.id)].map(item => item.id).join('、');
    const actions = editable && account.canWrite && !row.repairId
      ? link('修改', 'editMove:' + row.id) + link('撤销', 'deleteMove:' + row.id) : '';
    return [
      esc(row.date), pill(row.kind, row.kind === '出库' ? 'neutral' : ''),
      esc(stock[1]) + '<small>' + esc([stock[6] || row.part, stock[9]].filter(Boolean).join(' · ')) + '</small>',
      esc((row.kind === '入库' ? '+' : '−') + row.qty + ' ' + stock[2]),
      esc(venueLabel(row) || '—'), esc(platformLabel(row.originPlatform || 'RC')), esc(platformLabel(row.platform) || '—'), esc(row.takenBy || '—'), esc(row.note || '—'),
      esc(row.id), esc(related || '—'), actions
    ];
  }), columns, 2, [0, 1, 3]);
}

function shipmentCards(rows, editable = false) {
  return logisticsCards(rows.map(row => {
    const fields = [
      ['发货时间', esc(displayTime(row.when))], ['登记后台', esc(platformLabel(row.originPlatform || 'RC'))],
      ['使用平台', esc(platformLabel(row.platform) || '—')],
      ['车辆', esc(vehicleLabel(row) || '—')],
      ['物流公司', esc(row.carrier)],
      ['运单号', esc(row.tracking)],
      ['收货地址', esc(row.region), true],
      ['关联出库', esc(row.stockItems.map(item => item.moveId).join('、') || '—'), true],
      ['发货内容', esc([...shipmentItems(row), row.items].filter(Boolean).join('；') || '—'), true],
      ['备注', esc(row.note || '—'), true]
    ];
    const actions = editable ? link('修改', 'editShip:' + row.id) + link('撤销', 'deleteShipment:' + row.id) : '';
    return logisticsCard(esc(row.id), venueLabel(row), pill(platformLabel(row.platform) || '已发货', 'neutral'), fields, actions);
  }));
}

function returnIntakeCards(rows, editable = false) {
  return logisticsCards(rows.map(row => {
    const fields = [
      ['寄回场地', esc(venueLabel(row))], ['登记后台', esc(platformLabel(row.originPlatform || 'RC'))], ['使用平台', esc(platformLabel(row.platform) || '—')],
      ['收件时间', esc(displayTime(row.when))], ['寄回运单号', esc(row.inbound || '—')],
      ['寄回地址', esc(row.region || '—'), true], ['设备状况 / 备注', esc(row.note || '—'), true]
    ];
    return logisticsCard(esc(row.id), vehicleLabel(row), pill('归公司留存', 'neutral'), fields,
      editable ? link('撤销', 'deleteCompanyReturn:' + row.id) : '');
  }));
}

function traceContext(row) {
  const shipments = linkedShipments(row.id);
  const repairs = linkedRepairs(row.id);
  return {
    shipments, repairs,
    source: repairs.length ? '维修领料' : shipments.length ? '发货出库' : row.source === 'directUse' ? '库存领用' : '手工出库',
    platforms: [...new Set([recordPlatform(row), ...shipments.map(recordPlatform), ...repairs.map(recordPlatform), ...(row.followups || []).map(item => item.platform)].filter(Boolean))],
    destinations: [...new Set([venueLabel(row), ...shipments.map(venueLabel), ...repairs.map(venueLabel)].filter(Boolean))]
  };
}

function traceValues(row) {
  const context = traceContext(row);
  return [
    ...businessValues(row), ...partSearchValues(part(row.part)), equipmentLabel(row.device || ''),
    context.source, ...context.platforms, ...context.platforms.map(platformLabel), ...context.destinations,
    ...context.shipments.flatMap(item => [item.id, item.tracking, item.region, item.device, item.deviceName]),
    ...context.repairs.flatMap(item => [item.id, item.device, item.deviceName, item.issue]),
    ...(row.followups || []).flatMap(item => [item.date, item.partner, item.purpose, item.relatedRepair, platformLabel(item.platform), equipmentLabel(item.device || '')])
  ];
}

function traceCards(rows, editable = false) {
  return logisticsCards(rows.map(row => {
    const stock = part(row.part);
    const {source, shipments, repairs, platforms, destinations} = traceContext(row);
    const notes = (row.followups || []).map(item => {
      const details = [item.date, venueLabel(item), item.qty + ' ' + stock[2], item.purpose, platformLabel(item.platform), equipmentLabel(item.device || '')];
      return '<li>' + esc(details.filter(Boolean).join(' · ')) +
        (item.relatedRepair ? link('维修单 ' + item.relatedRepair, 'repairPreview:' + item.relatedRepair) : '') + '</li>';
    }).join('');
    const fields = [
      ['出库日期', esc(row.date)], ['出库编号', esc(row.id)], ['领用人', esc(row.takenBy || '—')],
      ['出库数量', esc(row.qty + ' ' + stock[2])], ['使用去向', esc(destinations.join('、') || '—')],
      ['用途', esc(row.note || '—'), true], ['使用平台', esc(platforms.map(platformLabel).join('、') || '—')],
      ['关联设备', esc(equipmentLabel(row.device || '') || '—')],
      ['发货记录', esc(shipments.map(item => item.id + ' · ' + item.tracking).join('、') || '—'), true],
      ['维修单', esc(repairs.map(item => item.id + ' · ' + vehicleLabel(item)).join('、') || '—'), true],
      ['下游使用', notes ? '<ul class="trace-notes">' + notes + '</ul>' : '—', true]
    ];
    const links = shipments.map(item => link('查看发货 ' + item.id, 'traceShipment:' + item.id))
      .concat(repairs.map(item => link('查看维修 ' + item.id, 'repairPreview:' + item.id))).join('');
    const canFollow = editable && !row.repairId && row.source !== 'directUse' && followupRemaining(row) > 0;
    return logisticsCard(esc(stock[1]), row.qty + ' ' + stock[2] + ' · ' + row.date, pill(source, 'neutral'),
      fields, links + (canFollow ? link('补记下游使用', 'traceFollowup:' + row.id) : ''));
  }));
}

function deviceUsageTable() {
  const rows = liveDevices().filter(([id, name]) => {
    const historyRows = data.history.filter(row => row.device === id);
    return matches(id, name, ...historyRows.flatMap(row => [row.partner, row.platform, platformLabel(row.platform)]))
      && (!platformFilter || historyRows.some(platformMatch));
  });
  return compactRecords(rows.map(([id, name]) => {
    const assignment = active(id);
    const actions = link('查看使用历史', 'history:' + id) + link('修改名称', 'editDevice:' + id)
      + (assignment ? link('修改领用方', 'editPartner:' + id) + link('修改平台', 'editPlatform:' + id)
        + link('登记归还', 'return:' + id) : link('撤销', 'deleteDevice:' + id));
    return [esc(name) + '<small>' + esc(id) + '</small>', pill(assignment ? '使用中' : '闲置'),
      esc(venueLabel(assignment) || '—'), esc(platformLabel(assignment?.platform) || '—'), esc(assignment?.date || '—'), actions];
  }), ['台账设备', '状态', '当前领用方', '使用平台', '领用日期', '操作'], 0, [1]);
}

function platformMatch(row) {
  return !platformFilter || recordPlatform(row) === platformFilter;
}

function platformFilterControl() {
  if (!['overview', 'moves', 'usage', 'shipping', 'repairs', 'logistics', 'staff'].includes(page)) return '';
  const label = page === 'staff' ? '登记后台' : '筛选业务平台';
  return '<select class="search platform-filter" data-platform-filter aria-label="' + label + '" title="' + label + '">'
    + '<option value="">全部平台</option>'
    + platformOptions(platformFilter) + '</select>';
}

function results() {
  const editable = account.canWrite;
  if (page === 'staff') return auditTimeline();
  if (page === 'stock') {
    return inventory(liveParts().filter(row => matches(...partSearchValues(row)) && (!lowOnly || row[4] <= row[5])));
  }
  if (page === 'products') {
    return productCards(catalogProducts().filter(row => matches(...productSearchValues(row))));
  }
  if (page === 'moves') {
    const rows = data.moves.filter(row => !row.deleted && platformMatch(row)
      && matches(...businessValues(row), ...partSearchValues(part(row.part)))).sort(byDate);
    const size = 8;
    const count = Math.max(1, Math.ceil(rows.length / size));
    movePage = Math.min(movePage, count);
    return movements(rows.slice((movePage - 1) * size, movePage * size), editable)
      + '<div class="pagination" aria-label="分页">'
      + (movePage > 1 ? button('上一页', 'movePage:' + (movePage - 1)) : '')
      + '<span>第 ' + movePage + ' / ' + count + ' 页 · 共 ' + rows.length + ' 条</span>'
      + (movePage < count ? button('下一页', 'movePage:' + (movePage + 1)) : '') + '</div>';
  }
  if (page === 'usage') {
    const rows = liveOutbound().filter(row =>
      (!platformFilter || traceContext(row).platforms.includes(platformFilter)) && matches(...traceValues(row))).sort(byDate);
    return '<div class="section-head"><h2>耗材流向</h2></div>' + traceCards(rows, editable)
      + '<div class="section-head"><h2>设备使用</h2></div>' + deviceUsageTable();
  }
  const shipments = liveShipments().filter(row => platformMatch(row) && matches(...shipmentSearchValues(row)));
  if (page === 'shipping') return shipmentCards(shipments, editable);
  const repairs = liveRepairs().filter(row => platformMatch(row) && matches(...repairFields(row)));
  if (page === 'repairs') {
    const returns = companyReturns().filter(row => platformMatch(row) && matches(...businessValues(row)));
    return '<div class="logistics-overview repair-workflow">'
      + panel('寄回留存', returnIntakeCards(returns, editable), button('＋ 登记寄回留存', 'companyReturn', true))
      + panel('寄修与返寄', repairCards(repairs, editable), button('＋ 登记寄修收件', 'repair', true)) + '</div>';
  }
  return '<div class="logistics-overview">'
    + panel('发货记录', shipmentCards(shipments), pill(shipments.length + ' 条', 'neutral'))
    + panel('设备维修', repairCards(repairs), pill(repairs.length + ' 条', 'neutral')) + '</div>';
}

function showToast(message) {
  const toast = document.querySelector('#toast');
  toast.textContent = message;
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => { toast.textContent = ''; }, 3800);
}

async function request(url, options = {}) {
  const response = await fetch(url, {credentials: 'same-origin', cache: 'no-store', ...options});
  const result = await response.json().catch(() => ({}));
  if (!response.ok || !result.ok) {
    const failure = new Error(result.message || '暂时无法连接，请刷新后重试。');
    failure.status = response.status;
    throw failure;
  }
  return result;
}

async function refreshData() {
  if (refreshing || saving) return;
  refreshing = true;
  try {
    const snapshot = await request(api);
    if (snapshot.revision >= revision) {
      originPlatform = snapshot.originPlatform || 'RC';
      connectedPlatforms = snapshot.connectedPlatforms || ['RC'];
      if (!data) platformFilter = originPlatform === 'RC' ? '' : originPlatform;
      revision = snapshot.revision;
      data = snapshot.state;
      account = snapshot.account;
      csrf = snapshot.csrf;
      redraw();
    }
  } catch (failure) {
    if (!data) {
      app.innerHTML = '<p class="empty" role="alert">' + esc(failure.message) + '</p>';
      document.querySelector('#storageStatus').textContent = '读取失败';
    }
    showToast(failure.message);
  } finally {
    refreshing = false;
  }
}

function inputField(label, name, value = '', required = false, limit = 200) {
  return field(label, '<input name="' + name + '" maxlength="' + limit + '" value="' + esc(value) + '"'
    + (required ? ' required' : '') + '>');
}

function quantityField(label, value = '', min = 1, max = 999999, name = 'qty', required = true) {
  return field(label, '<input name="' + name + '" type="number" min="' + min + '" max="' + max
    + '" step="1" value="' + esc(value) + '"' + (required ? ' required' : '') + '>');
}

function datedField(label, name, value, type = 'date') {
  const format = new Intl.DateTimeFormat('sv-SE', {timeZone: 'Asia/Shanghai', dateStyle: 'short', timeStyle: 'short'});
  const now = type === 'date' ? beijingToday() : format.format(new Date()).replace(' ', 'T');
  return field(label, '<input name="' + name + '" type="' + type + '" value="' + esc(value || now)
    + '" max="' + esc(now) + '" required>');
}

function platformOptions(selected) {
  return data.platforms.map(code => '<option value="' + esc(code) + '"' + (code === selected ? ' selected' : '')
    + '>' + esc(platformLabel(code)) + '</option>').join('');
}

function platformField(value = platformFilter, required = false, lookup = false) {
  const blank = lookup ? '全部平台查找' : '请选择平台';
  return field('使用平台' + (required ? '' : '（选填）'),
    '<select name="platform"' + (required ? ' required' : '') + '><option value="">' + blank + '</option>'
    + platformOptions(value) + '</select>');
}

function venueField(label, row, required = false) {
  return lookupField(label, 'partner', 'venues', {
    value: row?.partner, venueId: row?.venueId, required,
    source: row?.venueId ? row.venuePlatform || 'RC' : ''
  });
}

function lookupField(label, name, type, {value = '', required = false, venueId = '', source = '', vehicleName = ''} = {}) {
  const isVenue = type === 'venues';
  const fieldId = 'parts-lookup-' + name;
  const listId = fieldId + '-options';
  const placeholder = isVenue ? '搜索场地名称或编号，也可手填' : '搜索序列号、车名、图传编号或房间号';
  const selected = [platformLabel(source), vehicleName].filter(Boolean).join(' · ');
  return '<div class="lookup-field"><label for="' + fieldId + '">' + esc(label) + '</label>'
    + '<div class="lookup-control"><input id="' + fieldId + '" name="' + name
    + '" maxlength="' + (isVenue ? '160' : '100') + '" autocomplete="off" placeholder="' + placeholder
    + '" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="' + listId
    + '" data-lookup="' + type + '" data-source="' + esc(source) + '" data-selected-value="' + esc(value) + '" data-venue-id="' + esc(venueId || '')
    + '" value="' + esc(value) + '"' + (required ? ' required' : '') + '>'
    + (isVenue ? '<button type="button" class="lookup-toggle" data-lookup-toggle aria-label="展开场地列表"'
      + ' aria-controls="' + listId + '" aria-expanded="false"></button>' : '')
    + '</div><small class="muted" data-lookup-selection>' + esc(selected) + '</small><div class="lookup-dropdown" hidden>'
    + '<div class="lookup-options" id="' + listId + '" role="listbox" aria-label="' + (isVenue ? '场地' : '车辆搜索结果') + '"></div>'
    + '<small class="lookup-status muted" role="status"></small></div></div>';
}

function formDialog(title, action, id, fields, label = '保存') {
  openModal(title, '<form data-kind="' + action + '" data-device="' + esc(id || '') + '" data-revision="' + revision + '">' + fields
    + '<p class="error" role="alert"></p><div class="actions"><button type="submit" class="btn primary">'
    + esc(label) + '</button>' + button('取消', 'close') + '</div></form>');
}

function catalogueDialog(action, id, suggestedName = '') {
  if (action === 'addPart' || action === 'edit') {
    const adding = action === 'addPart';
    const row = adding ? [] : part(id);
    if (!row) return;
    const fromInbound = adding && id === 'in';
    const minimum = quantityField('低库存预警值', row[5] ?? 0, 0, 999999, 'minimum');
    const initialStock = adding && !fromInbound
      ? quantityField('初始库存（选填）', '', 0, 999999, 'initialQty', false) : '';
    const fields = inputField('配件名称', 'name', adding ? suggestedName : row[1], true, 60)
      + inputField('规格（选填）', 'spec', row[9], false, 120)
      + '<div class="form-grid">' + inputField('单位', 'unit', row[2] || '件', true, 12)
      + (initialStock || minimum) + '</div>'
      + (initialStock ? minimum : '')
      + (adding ? '<p class="muted">关联编号在保存时按北京时间生成。</p>'
        : inputField('关联编号（选填）', 'partCode', row[6], false, 60));
    formDialog(adding ? '新增配件' : '修改配件', action, id, fields, fromInbound ? '保存并返回入库' : '保存');
    return;
  }
  const product = action === 'addProduct' ? {} : action === 'editProduct'
    ? {name: part(id)?.[1], info: part(id)?.[8]} : data.products.find(row => row.id === id && !row.deleted);
  if (!product) return;
  const name = action === 'editProduct' ? '<p class="muted">' + esc(product.name) + '</p>'
    : inputField('商品名称', 'name', product.name, true, 60);
  formDialog(action === 'addProduct' ? '新增配件商品' : '修改商品资料', action, id, name + productFields(product.info));
}

function prepareProductUpload(input) {
  const status = input.form.querySelector('[data-product-image-status]');
  const file = input.files[0];
  if (!file) {
    productUploads.delete(input);
    status.textContent = '';
    status.classList.remove('error');
    return Promise.resolve('');
  }
  const current = productUploads.get(input);
  if (current?.file === file) return current.promise;

  status.classList.remove('error');
  status.textContent = file.size > productImageLimit ? '正在压缩图片…' : '正在读取图片…';
  const isCurrent = () => input.isConnected && input.files[0] === file;
  const sizeLabel = bytes => Math.ceil(bytes / 1024) + ' KB';
  const promise = compressProductImage(file).then(async image => {
    const value = await readProductImage(image);
    if (isCurrent()) {
      status.textContent = image === file ? '图片大小 ' + sizeLabel(image.size)
        : '已压缩 ' + sizeLabel(file.size) + ' → ' + sizeLabel(image.size);
    }
    return value;
  });
  productUploads.set(input, {file, promise});
  promise.catch(error => {
    if (isCurrent()) {
      status.textContent = error.message;
      status.classList.add('error');
    }
  });
  return promise;
}

function inboundSourceField(value) {
  const selected = value || data.inboundSources[0];
  const custom = !data.inboundSources.includes(selected);
  return field('入库来源', '<select name="inboundSource">'
    + data.inboundSources.map(source => '<option value="' + esc(source) + '"' + (source === selected ? ' selected' : '')
      + '>' + esc(source) + '</option>').join('')
    + '<option value="__other__"' + (custom ? ' selected' : '') + '>手动填写</option></select>')
    + '<div data-custom-source' + (custom ? '' : ' hidden') + '>'
    + inputField('其他入库来源', 'customSource', custom ? selected : '', custom, 160) + '</div>';
}

function movementDialog(action, id) {
  const editing = action === 'editMove';
  const row = editing ? data.moves.find(item => item.id === id && !item.deleted) : {};
  if (!row) return;
  const kind = editing ? row.kind : action === 'in' ? '入库' : action === 'use' ? '库存领用' : '出库';
  if (action !== 'in' && !liveParts().length) {
    openModal('登记' + kind, '<p class="empty">请先新增需要登记的配件。</p>' + button('新增配件', 'addPart:' + action, true));
    return;
  }
  const selectedPart = editing ? '<p class="muted">' + esc(part(row.part)[1]) + '</p>' : partPicker(id, action === 'in');
  const isIn = kind === '入库';
  const fields = datedField('日期', 'date', row.date) + selectedPart + quantityField('数量', row.qty)
    + (isIn ? inboundSourceField(row.partner) : platformField(row.platform, false, true)
      + inputField('领用人（选填）', 'takenBy', row.takenBy, false, 60)
      + venueField('加盟商 / 使用去向（选填）', row))
    + (action === 'use' ? field('关联台账设备（选填）', '<select name="device"><option value="">请选择</option>'
      + options(liveDevices()) + '</select>') : '')
    + inputField(isIn ? '备注（选填）' : '用途 / 备注（选填）', 'note', row.note);
  formDialog((editing ? '修改' : '登记') + kind, action, editing ? id : '', fields);
  if (action === 'in') filterPartChoices(modal.querySelector('[data-part-search]'));
}

function addInboundPart() {
  const form = modal.querySelector('form[data-kind="in"]');
  if (!form || saving) return;
  if (Number(form.dataset.revision) !== revision) updateInboundPicker(form);
  if (form.querySelector('[data-part-empty]').hidden) return;
  const query = form.querySelector('[data-part-search]').value.trim();
  inboundDraft = form;
  catalogueDialog('addPart', 'in', Array.from(query).slice(0, 60).join(''));
  modal.querySelector('[name="name"]').focus();
}

function updateInboundPicker(form, newPartId) {
  const picker = form.querySelector('.part-picker');
  const selectedPart = newPartId || picker.querySelector('[name="part"]:checked')?.value;
  const query = newPartId ? part(newPartId)?.[1] || '' : picker.querySelector('[data-part-search]').value;
  picker.outerHTML = partPicker(selectedPart, true);
  form.dataset.revision = revision;
  const input = form.querySelector('[data-part-search]');
  input.value = query;
  filterPartChoices(input);
  return input;
}

function returnToInbound(newPartId) {
  const form = inboundDraft;
  inboundDraft = null;
  openModal('登记入库', '');
  modal.append(form);
  const search = updateInboundPicker(form, newPartId);
  (newPartId ? form.elements.qty : search).focus();
  return form;
}

function equipmentDialog(action, id) {
  const names = {
    addDevice: '新增台账设备', editDevice: '修改设备名称', assign: '登记设备使用',
    return: '登记设备归还', editPartner: '修改领用方', editPlatform: '修改使用平台'
  };
  let fields;
  if (action === 'addDevice' || action === 'editDevice') {
    fields = inputField('设备名称', 'name', device(id)?.[1], true, 60)
      + '<p class="muted">保存后按台账设备编号查找和登记领用。</p>';
  } else if (action === 'assign') {
    const available = liveDevices().filter(([code]) => !active(code));
    if (!available.length) {
      openModal(names[action], '<p class="empty">请先新增台账设备，或归还已领用的设备。</p>'
        + button('新增设备', 'addDevice', true));
      return;
    }
    fields = datedField('领用日期', 'date')
      + field('台账设备', '<select name="device" required>' + options(available) + '</select>')
      + platformField(undefined, false, true) + venueField('领用方', null, true)
      + inputField('备注（选填）', 'note');
  } else {
    const assignment = active(id);
    if (!assignment) return;
    fields = action === 'return' ? '<p>' + esc(equipmentLabel(id)) + '</p>' + datedField('归还日期', 'date')
      : action === 'editPartner' ? venueField('领用方', assignment, true) : platformField(assignment.platform);
  }
  formDialog(names[action], action, id, fields);
}

function followupDialog(id) {
  const row = liveOutbound().find(item => item.id === id);
  if (!row || row.repairId || row.source === 'directUse' || followupRemaining(row) < 1) return;
  const repairOptions = liveRepairs().map(repair => [repair.id, vehicleLabel(repair)]);
  const fields = datedField('实际使用日期', 'date')
    + quantityField('实际使用数量', 1, 1, followupRemaining(row))
    + platformField(row.platform, false, true) + venueField('实际使用方 / 去向（选填）', row)
    + inputField('用途（选填）', 'purpose')
    + field('关联台账设备（选填）', '<select name="device"><option value="">请选择</option>' + options(liveDevices()) + '</select>')
    + field('关联维修单（选填）', '<select name="relatedRepair"><option value="">请选择</option>' + options(repairOptions) + '</select>')
    + '<p class="muted">补记内容关联出库记录 ' + esc(id) + '。</p>';
  formDialog('补记耗材使用', 'traceFollowup', id, fields);
}

function referenceOptions(shipment, forRepair = false) {
  return liveOutbound().flatMap(row => {
    if (row.repairId || row.source === 'directUse') return [];
    const selection = shipment?.stockItems.find(item => item.moveId === row.id);
    const {shipped, repaired, used} = allocated(row, shipment?.id);
    const available = row.qty - repaired - (forRepair ? Math.max(shipped, used) : shipped);
    if (available < 1) return [];
    const stock = part(row.part);
    const details = [row.id, stock[1], stock[9], available + ' ' + stock[2], row.date, row.partner];
    return [{id: row.id, label: details.filter(Boolean).join(' · '), available, selection}];
  });
}

function shippingPicker(shipment) {
  const rows = referenceOptions(shipment).map(item => {
    const checked = item.selection ? ' checked' : '';
    const disabled = item.selection ? '' : ' disabled';
    return '<div class="stock-reference" data-part-key="' + esc(item.label.toLowerCase()) + '">'
      + '<input name="ship-part:' + esc(item.id) + '" type="checkbox" data-ship-select aria-label="' + esc(item.label) + '"' + checked + '>'
      + '<span>' + esc(item.label) + '</span><input name="ship-qty:' + esc(item.id)
      + '" type="number" min="1" max="' + item.available + '" value="' + (item.selection?.qty || item.available)
      + '" data-ship-qty aria-label="本次发货数量" required' + disabled + '></div>';
  });
  if (!rows.length) return '<p class="muted">要发仓库配件时，先登记出库。</p>';
  return '<fieldset class="part-picker"><legend>关联已出库配件（选填）</legend>'
    + '<input type="search" class="search" data-part-search aria-label="搜索出库记录" placeholder="输入配件名称或出库编号">'
    + '<div class="part-choices">' + rows.join('') + '</div><p class="muted" data-part-empty hidden>没有匹配的出库记录。</p></fieldset>';
}

function logisticsDialog(action, id) {
  const titles = {
    ship: '登记发货', editShip: '修改发货', repair: '登记寄修收件',
    editRepair: '修改寄修收件', companyReturn: '登记寄回留存',
    repairDispatch: '登记维修返寄', finishRepair: '登记维修完成'
  };
  const shipment = action === 'editShip' ? liveShipments().find(row => row.id === id) : undefined;
  const repair = id ? liveRepairs().find(row => row.id === id) : undefined;
  const timeLabel = ['ship', 'editShip'].includes(action) ? '发货时间'
    : action === 'repairDispatch' ? '返寄时间' : action === 'finishRepair' ? '完工时间' : '收件时间';
  const serial = (row, required) =>
    lookupField('车辆序列号' + (required ? '' : '（选填）'), 'device', 'vehicles',
      {value: row?.device, required, source: (row?.vehicleLinked ?? Boolean(row?.deviceName)) ? row.vehiclePlatform || row.platform || 'RC' : '',
        vehicleName: row?.deviceName});
  let fields = datedField(timeLabel + '（北京时间）', 'when', (shipment || (action === 'editRepair' ? repair : null))?.when, 'datetime-local');
  if (action === 'ship' || action === 'editShip') {
    fields += platformField(shipment?.platform, false, true)
      + serial(shipment, false) + venueField('收货场地 / 加盟商', shipment, true)
      + inputField('收货地址', 'region', shipment?.region, true, 240)
      + shippingPicker(shipment)
      + inputField('临时配件或其他发货内容（选填）', 'items', shipment?.items, false, 250)
      + inputField('物流公司', 'carrier', shipment?.carrier, true, 80)
      + inputField('运单号', 'tracking', shipment?.tracking, true, 80)
      + inputField('备注（选填）', 'note', shipment?.note);
  } else if (action === 'finishRepair') {
    fields += inputField('维修处理结果', 'result', '', true, 250)
      + field('维修服务费（元，选填）', '<input name="serviceFee" inputmode="decimal" maxlength="12">');
  } else if (action === 'repairDispatch') {
    fields += venueField('返寄场地 / 收货方', repair, true)
      + inputField('返寄地址（选填）', 'region', repair?.region, false, 240)
      + inputField('物流公司', 'carrier', '', true, 80)
      + inputField('运单号', 'tracking', '', true, 80)
      + inputField('备注（选填）', 'note');
  } else {
    fields += platformField(repair?.platform, true, true)
      + serial(repair, true) + venueField('寄回场地 / 加盟商', repair, true)
      + inputField('寄回地址（选填）', 'region', repair?.region, false, 240)
      + inputField('寄回运单号（选填）', 'inbound', repair?.inbound, false, 80)
      + (action === 'companyReturn' ? '' : inputField('故障或改车说明', 'issue', repair?.issue, true, 240))
      + inputField('备注（选填）', 'note', repair?.note);
  }
  formDialog(titles[action], action, id, fields);
}

function repairMaterialDialog(action, id) {
  const repair = liveRepairs().find(row => row.id === id);
  if (!repair || repair.completed) return;
  let fields;
  const titles = {repairSelf: '登记自购配件', repairStock: '维修领料出库', repairExisting: '关联已有出库'};
  if (action === 'repairSelf') {
    fields = inputField('配件名称', 'item', '', true, 80) + inputField('单位', 'unit', '件', true, 12);
  } else if (action === 'repairExisting') {
    const choices = referenceOptions(undefined, true);
    if (!choices.length) {
      openModal(titles[action], '<p class="empty">暂无可关联的出库记录。</p>' + button('返回维修详情', 'repairView:' + id));
      return;
    }
    fields = field('出库记录', '<select name="moveId" required>'
      + options(choices.map(row => [row.id, row.label])) + '</select>');
  } else {
    if (!liveParts().some(row => row[4] > 0)) {
      openModal(titles[action], '<p class="empty">当前库存没有可领用的配件。</p>'
        + button('关联已有出库', 'repairExisting:' + id) + button('返回维修详情', 'repairView:' + id));
      return;
    }
    fields = partPicker();
  }
  fields += quantityField('用量', 1) + field('单价（元，选填）', '<input name="price" inputmode="decimal" maxlength="12">');
  formDialog(titles[action], action === 'repairExisting' ? 'repairStock' : action, id, fields);
}

function cancelDialog(action, id) {
  const labels = {
    deletePart: '配件', deleteDevice: '台账设备', deleteMove: '出入库记录', deleteShipment: '发货记录',
    deleteRepair: '维修单', deleteCompanyReturn: '寄回留存记录', deleteCatalog: '配件商品'
  };
  const notes = {
    deleteMove: '撤销会冲正这笔库存变动。有关联业务时需要先处理相关单据。',
    deleteRepair: '维修单直接登记出库的领料会加回库存。',
    deleteShipment: '发货与出库记录的关联将解除，库存调整由出入库记录处理。'
  };
  const fields = '<p>' + esc((notes[action] || '记录将从正常列表移除，并保留撤销操作。') + ' 编号 ' + id) + '</p>'
    + inputField('撤销原因（选填）', 'reason') + inputField('输入「撤销」确认', 'confirmDelete', '', true, 10);
  formDialog('撤销' + labels[action], action, id, fields, '确认撤销');
}

function cancelLookup() {
  for (const entry of lookupRequests.values()) {
    clearTimeout(entry.timer);
    entry.controller.abort();
  }
  lookupRequests.clear();
}

function cancelLookupRequest(input) {
  const pending = lookupRequests.get(input);
  if (!pending) return;
  clearTimeout(pending.timer);
  pending.controller.abort();
  lookupRequests.delete(input);
}

function setLookupOpen(input, open) {
  const field = input.closest('.lookup-field');
  const dropdown = field.querySelector('.lookup-dropdown');
  input.setAttribute('aria-expanded', String(open));
  dropdown.hidden = !open;
  const toggle = field.querySelector('[data-lookup-toggle]');
  if (toggle) {
    toggle.setAttribute('aria-expanded', String(open));
    toggle.setAttribute('aria-label', open ? '收起场地列表' : '展开场地列表');
  }
  if (!open) input.removeAttribute('aria-activedescendant');
  return dropdown;
}

function closeLookup(input) {
  cancelLookupRequest(input);
  setLookupOpen(input, false);
}

function lookupOption(input, row, index) {
  const option = document.createElement('button');
  option.type = 'button';
  option.className = 'lookup-option';
  option.id = input.id + '-option-' + index;
  option.tabIndex = -1;
  option.setAttribute('role', 'option');
  option.setAttribute('aria-selected', 'false');
  option.dataset.platform = row.platform;
  if (input.dataset.lookup === 'venues') {
    option.dataset.venueId = row.id;
    option.dataset.lookupValue = row.id + ' · ' + (row.venue_name ?? '');
    option.textContent = platformLabel(row.platform) + ' · ' + option.dataset.lookupValue;
    return option;
  }
  option.dataset.lookupValue = row.serial_number;
  const title = document.createElement('span');
  option.dataset.vehicleName = row.name || row.share_name || '';
  title.textContent = [platformLabel(row.platform), row.serial_number, option.dataset.vehicleName].filter(Boolean).join(' · ');
  option.append(title);
  const equipment = [
    ['共享名称', row.share_name !== option.dataset.vehicleName ? row.share_name : ''],
    ['场地', row.venue_name],
    ['图传', row.image_device_serial],
    ['备用图传', row.bk_image_device_serial],
    ['房间号', row.image_device_room_id]
  ].filter(([, value]) => value !== null && value !== undefined && value !== '');
  if (equipment.length) {
    const details = document.createElement('small');
    details.textContent = equipment.map(([label, value]) => label + ' ' + value).join(' · ');
    option.append(details);
  }
  return option;
}

function startLookup(input, query = input.value.trim(), delay = 240) {
  const type = input.dataset.lookup;
  const scope = input.form.elements.platform?.value || '';
  if (type === 'vehicles' && !query) {
    closeLookup(input);
    return;
  }
  cancelLookupRequest(input);
  const dropdown = setLookupOpen(input, true);
  const list = dropdown.querySelector('[role="listbox"]');
  const status = dropdown.querySelector('.lookup-status');
  input.removeAttribute('aria-activedescendant');
  list.replaceChildren();
  status.textContent = type === 'venues' ? '正在加载场地…' : '正在搜索车辆…';
  if (scope && !connectedPlatforms.includes(scope)) {
    status.textContent = platformLabel(scope) + '尚未接入查询，可手填' + (type === 'venues' ? '场地名称。' : '车辆序列号。');
    return;
  }
  const controller = new AbortController();
  const timer = setTimeout(async () => {
    try {
      const params = new URLSearchParams({lookup: type, q: query, platform: scope});
      const result = await request(api + '?' + params, {signal: controller.signal});
      if (controller.signal.aborted || !input.isConnected || !modal.open) return;
      const options = result.items.map((row, index) => lookupOption(input, row, index));
      list.replaceChildren(...options);
      const unavailable = (result.unavailablePlatforms || []).map(platformLabel);
      const empty = options.length ? '' : type === 'venues' ? '未找到匹配场地，可手填名称。' : '未找到匹配车辆。';
      status.textContent = [empty, unavailable.length ? unavailable.join('、') + '暂未返回查询结果。' : ''].filter(Boolean).join(' ');
    } catch (failure) {
      if (!controller.signal.aborted && input.isConnected && modal.open) status.textContent = failure.message;
    } finally {
      if (lookupRequests.get(input)?.controller === controller) lookupRequests.delete(input);
    }
  }, delay);
  lookupRequests.set(input, {timer, controller});
}

function clearLookupIdentity(input) {
  input.dataset.source = '';
  input.dataset.venueId = '';
  input.dataset.selectedValue = '';
  input.closest('.lookup-field').querySelector('[data-lookup-selection]').textContent = '';
}

function updateLookupScope(form, scope) {
  for (const input of form.querySelectorAll('[data-lookup]')) {
    closeLookup(input);
    if (scope && input.dataset.source && input.dataset.source !== scope) {
      input.value = '';
      clearLookupIdentity(input);
    }
  }
}

function selectLookupOption(input, option) {
  const platform = option.dataset.platform;
  const selector = input.form.elements.platform;
  if (selector && !selector.value) {
    selector.value = platform;
    updateLookupScope(input.form, platform);
  }
  input.value = option.dataset.lookupValue;
  input.dataset.selectedValue = input.value;
  input.dataset.source = platform;
  input.dataset.venueId = option.dataset.venueId || '';
  input.closest('.lookup-field').querySelector('[data-lookup-selection]').textContent =
    [platformLabel(platform), option.dataset.vehicleName].filter(Boolean).join(' · ');
  input.focus();
  closeLookup(input);
}

function openVenueLookup(input) {
  const query = input.value === input.dataset.selectedValue ? '' : input.value.trim();
  startLookup(input, query, 0);
}

function openBackup() {
  openModal('数据备份与交接',
    '<p class="muted">导出当前的库存、设备、发货、维修和操作记录。商品图片由 RC 后台集中保存。</p>'
    + button('导出当前数据', 'exportBackup', true));
}

function downloadBackup() {
  const payload = JSON.stringify({format: 'rc-parts-equipment-online', version: 1, exportedAt: new Date().toISOString(), data});
  const url = URL.createObjectURL(new Blob([payload], {type: 'application/json'}));
  const save = document.createElement('a');
  save.href = url;
  save.download = 'RC配件设备管理数据-' + beijingToday() + '.json';
  document.body.append(save);
  save.click();
  save.remove();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}

function openAction(action, id) {
  if (action === 'addPart' && id === 'in') {
    addInboundPart();
  } else if (['addPart', 'edit', 'editProduct', 'addProduct', 'editCatalog'].includes(action)) {
    catalogueDialog(action, id);
  } else if (['in', 'out', 'use', 'editMove'].includes(action)) {
    movementDialog(action, id);
  } else if (['addDevice', 'editDevice', 'assign', 'return', 'editPartner', 'editPlatform'].includes(action)) {
    equipmentDialog(action, id);
  } else if (['ship', 'editShip', 'repair', 'editRepair', 'companyReturn', 'repairDispatch', 'finishRepair'].includes(action)) {
    logisticsDialog(action, id);
  } else if (['repairStock', 'repairExisting', 'repairSelf'].includes(action)) {
    repairMaterialDialog(action, id);
  } else if (action === 'traceFollowup') {
    followupDialog(id);
  } else if (action.startsWith('delete') && writeActions.has(action)) {
    cancelDialog(action, id);
  }
}

document.addEventListener('click', event => {
  const control = event.target.closest('[data-action]');
  if (!control) return;
  const [action, id] = control.dataset.action.split(':');
  if (action === 'refresh') {
    refreshData();
    return;
  }
  if (!data || !showAction(action)) return;
  switch (action) {
    case 'page':
      if (!Object.hasOwn(pages, id)) return;
      page = id;
      filter = '';
      globalQuery = '';
      lowOnly = false;
      movePage = 1;
      redraw();
      break;
    case 'low':
      lowOnly = !lowOnly;
      redraw();
      break;
    case 'movePage':
      movePage = Number(id);
      document.querySelector('#results').innerHTML = results();
      break;
    case 'close':
      if (saving) break;
      if (inboundDraft) returnToInbound();
      else modal.close();
      break;
    case 'history':
      history(id);
      break;
    case 'audit':
      auditDetail(Number(id));
      break;
    case 'auditWeek':
      auditWeekDetail(Number(id));
      break;
    case 'auditFilter':
      auditFilter = id;
      document.querySelector('#results').innerHTML = results();
      break;
    case 'repairPreview':
    case 'repairView':
      repairView(id, action === 'repairPreview' || !account.canWrite);
      break;
    case 'repairShare':
      repairShare(id);
      break;
    case 'printRepair':
      if (modal.open && modal.classList.contains('repair-share')) window.print();
      break;
    case 'traceShipment': {
      const row = liveShipments().find(item => item.id === id);
      if (row) openModal('发货单 · ' + esc(id), shipmentCards([row]).replace('<details ', '<details open '));
      break;
    }
    case 'backup':
      openBackup();
      break;
    case 'exportBackup':
      downloadBackup();
      break;
    default:
      openAction(action, id);
  }
});

document.addEventListener('keydown', event => {
  if (!(event.ctrlKey || event.metaKey) || event.key.toLowerCase() !== 'k' || modal.open) return;
  const search = document.querySelector('#globalSearch');
  if (!search) return;
  event.preventDefault();
  search.focus();
  search.select();
});

app.addEventListener('input', event => {
  const input = event.target;
  if (input.type !== 'search') return;
  if (input.id === 'globalSearch') {
    globalQuery = input.value;
    renderGlobal();
    return;
  }
  filter = input.value;
  movePage = 1;
  document.querySelector('#results').innerHTML = results();
});

app.addEventListener('change', event => {
  if (!event.target.matches('[data-platform-filter]')) return;
  platformFilter = event.target.value;
  movePage = 1;
  redraw();
});

modal.addEventListener('focusin', event => {
  const input = event.target;
  if (input.matches('[data-lookup="venues"][aria-expanded="false"]')) openVenueLookup(input);
});

modal.addEventListener('focusout', event => {
  const field = event.target.closest('.lookup-field');
  if (field && !field.contains(event.relatedTarget)) closeLookup(field.querySelector('[data-lookup]'));
});

modal.addEventListener('mousedown', event => {
  if (event.target.closest('.lookup-option, [data-lookup-toggle]')) event.preventDefault();
});

modal.addEventListener('click', event => {
  const control = event.target.closest('.lookup-option, [data-lookup-toggle]');
  if (!control) return;
  const input = control.closest('.lookup-field').querySelector('[data-lookup]');
  if (control.matches('.lookup-option')) {
    selectLookupOption(input, control);
  } else if (input.getAttribute('aria-expanded') === 'true') {
    closeLookup(input);
  } else {
    input.focus();
    startLookup(input, '', 0);
  }
});

modal.addEventListener('keydown', event => {
  const input = event.target;
  if (event.isComposing || !input.matches('[data-lookup]')) return;
  const open = input.getAttribute('aria-expanded') === 'true';
  if (event.key === 'Escape' && open) {
    event.preventDefault();
    closeLookup(input);
    return;
  }
  const arrow = event.key === 'ArrowDown' || event.key === 'ArrowUp';
  if (!arrow && (event.key !== 'Enter' || !open)) return;
  if (!open && input.dataset.lookup === 'vehicles'
    && !input.value.trim()) return;
  event.preventDefault();
  if (!open) {
    if (input.dataset.lookup === 'venues') openVenueLookup(input);
    else startLookup(input, input.value.trim(), 0);
    return;
  }
  const list = document.getElementById(input.getAttribute('aria-controls'));
  const options = Array.from(list.children);
  const active = input.getAttribute('aria-activedescendant');
  const index = options.findIndex(option => option.id === active);
  if (!arrow) {
    if (index >= 0) selectLookupOption(input, options[index]);
    return;
  }
  if (!options.length) return;
  const next = event.key === 'ArrowDown' ? Math.min(index + 1, options.length - 1)
    : index < 0 ? options.length - 1 : Math.max(0, index - 1);
  if (index >= 0) options[index].setAttribute('aria-selected', 'false');
  options[next].setAttribute('aria-selected', 'true');
  input.setAttribute('aria-activedescendant', options[next].id);
  options[next].scrollIntoView({block: 'nearest'});
});

function filterPartChoices(input) {
  const picker = input.closest('.part-picker');
  const query = input.value.trim().toLowerCase();
  const isInbound = input.form.dataset.kind === 'in';
  let matchesPart = false;
  for (const row of picker.querySelectorAll('[data-part-key]')) {
    row.hidden = !row.dataset.partKey.includes(query);
    matchesPart ||= !row.hidden;
    if (isInbound) {
      const radio = row.querySelector('[name="part"]');
      radio.disabled = row.hidden;
      if (row.hidden) radio.checked = false;
    }
  }
  picker.querySelector('[data-part-empty]').hidden = matchesPart;
  if (isInbound) input.form.querySelector('[type="submit"]').disabled = saving || !matchesPart;
}

modal.addEventListener('input', event => {
  const input = event.target;
  if (event.isComposing) return;
  if (input.matches('[data-lookup]')) {
    if (input.value !== input.dataset.selectedValue) clearLookupIdentity(input);
    startLookup(input);
  }
  if (input.matches('[data-part-search]')) filterPartChoices(input);
});

modal.addEventListener('compositionend', event => {
  if (event.target.matches('[data-lookup]')) {
    if (event.target.value !== event.target.dataset.selectedValue) clearLookupIdentity(event.target);
    startLookup(event.target);
  }
  if (event.target.matches('[data-part-search]')) filterPartChoices(event.target);
});

modal.addEventListener('change', event => {
  const input = event.target;
  if (input.name === 'productImage') prepareProductUpload(input);
  if (input.name === 'inboundSource') {
    const custom = input.value === '__other__';
    const source = input.form.elements.customSource;
    source.closest('[data-custom-source]').hidden = !custom;
    source.required = custom;
    if (custom) source.focus();
  }
  if (input.name === 'platform') updateLookupScope(input.form, input.value);
  if (input.matches('[data-ship-select]')) {
    input.closest('.stock-reference').querySelector('[data-ship-qty]').disabled = !input.checked;
  }
});
modal.addEventListener('close', cancelLookup);
modal.addEventListener('cancel', event => {
  if (saving || inboundDraft) event.preventDefault();
  if (!saving && inboundDraft) returnToInbound();
});

modal.addEventListener('submit', async event => {
  event.preventDefault();
  const form = event.target;
  if (!account.canWrite || saving || !form.dataset.kind) return;
  const action = form.dataset.kind;
  const id = form.dataset.device;
  const button = form.querySelector('[type="submit"]');
  const error = form.querySelector('.error');
  const fields = Object.fromEntries(new FormData(form));
  const expectedRevision = Number(form.dataset.revision);
  const addingInboundPart = action === 'addPart' && id === 'in';
  error.textContent = '';
  saving = true;
  button.disabled = true;
  let refreshAfterError = false;
  try {
    for (const input of form.querySelectorAll('[data-lookup]')) {
      const selected = input.value === input.dataset.selectedValue;
      if (input.dataset.lookup === 'venues') {
        fields.venueId = selected ? input.dataset.venueId : '';
        fields.venuePlatform = selected ? input.dataset.source : '';
      } else {
        fields.vehiclePlatform = selected ? input.dataset.source : '';
      }
    }
    if (action === 'assign') {
      await saveAction(action, fields.device, fields, expectedRevision);
    } else {
      if (fields.inboundSource) {
        fields.partner = fields.inboundSource === '__other__' ? fields.customSource : fields.inboundSource;
      }
      if (action === 'ship' || action === 'editShip') {
        fields.stockItems = Object.keys(fields).filter(key => key.startsWith('ship-part:')).map(key => {
          const moveId = key.slice('ship-part:'.length);
          return {moveId, qty: fields['ship-qty:' + moveId]};
        });
      }
      const imageInput = form.elements.productImage;
      const chosenImage = imageInput?.files[0];
      if (chosenImage) {
        const imageData = await prepareProductUpload(imageInput);
        if (imageInput.files[0] !== chosenImage) throw new Error('图片已更换，请再点一次保存。');
        fields.productImageData = imageData;
      }
      delete fields.productImage;
      const saved = await saveAction(action, id, fields, expectedRevision);
      if (addingInboundPart) {
        returnToInbound(saved.recordId);
      } else if (action === 'addPart' && ['out', 'use'].includes(id)) {
        movementDialog(id, saved.recordId);
      }
      if (action === 'repairStock' || action === 'repairSelf') repairView(id);
    }
  } catch (failure) {
    refreshAfterError = failure.status === 409;
    if (refreshAfterError && action !== 'in' && !addingInboundPart) {
      modal.close();
      showToast(failure.message);
    } else {
      error.textContent = failure.message;
    }
  } finally {
    saving = false;
    button.disabled = false;
    const inboundSearch = modal.querySelector('form[data-kind="in"] [data-part-search]');
    if (modal.open && inboundSearch) filterPartChoices(inboundSearch);
  }
  if (refreshAfterError) {
    await refreshData();
    if (revision !== expectedRevision && modal.open && form.isConnected) {
      const inbound = addingInboundPart ? returnToInbound() : form;
      if (action === 'in') updateInboundPicker(inbound);
      inbound.querySelector('.error').textContent = '库存已更新，请核对配件后继续。';
    }
  }
});

async function saveAction(action, id, fields, expectedRevision) {
  const snapshot = await request(api, {
    method: 'POST',
    headers: {'Content-Type': 'application/json', 'X-RC-Parts-CSRF': csrf},
    body: JSON.stringify({action, id, revision: expectedRevision, fields})
  });
  data = snapshot.state;
  revision = snapshot.revision;
  modal.close();
  redraw();
  showToast('已保存');
  return snapshot;
}

window.addEventListener('focus', () => {
  if (!modal.open && !document.activeElement?.matches('input, select')) refreshData();
});
refreshData();
