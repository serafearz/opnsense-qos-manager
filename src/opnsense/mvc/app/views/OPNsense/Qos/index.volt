{#
 # Copyright (c) 2026 os-qos-manager contributors
 # SPDX-License-Identifier: BSD-2-Clause
 #}
<script>
'use strict';
function safe(v){ return $('<div>').text(v === undefined || v === null || v === '' ? '—' : v).html(); }
function attr(v){ return $('<div>').text(v === undefined || v === null ? '' : String(v)).html().replace(/"/g,'&quot;'); }
var GATEWAYS=[];          // [{key,gateway,label,type,exists}]
var LINES=[];             // [{name,label,...}]
var POLICY_INTERFACES=[];
var PROVIDER_DOMAINS={};
function gatewayLabel(key){ var g=GATEWAYS.filter(function(x){return x.key===key;})[0]; return g ? g.label : key; }
function gatewayOptions(selected, withDefault){
    var html=withDefault?'<option value="default">Default (no override)</option>':'';
    GATEWAYS.forEach(function(g){
        html+='<option value="'+attr(g.key)+'"'+(g.key===selected?' selected':'')+(g.exists?'':' disabled')+'>'+safe(g.label+(g.exists?'':' (missing)'))+'</option>';
    });
    return html;
}
function fillGatewaySelects(){
    $('.qos-gw-select').each(function(){ var v=$(this).val(); $(this).html(gatewayOptions(v, $(this).data('default')==1)); if(v){$(this).val(v);} });
}
function rows(items, columns){
    return items.map(function(r){ return '<tr>'+columns.map(function(c){ return '<td>'+safe(r[c])+'</td>'; }).join('')+'</tr>'; }).join('');
}
function kbitText(k){ return k ? (k/1000).toFixed(1) : '0.0'; }
function refreshQos(){
    ajaxGet('/api/qos/status/overview', {}, function(d){
        POLICY_INTERFACES=d.interface_options||POLICY_INTERFACES;
        $('#qos-mode').text(d.mode||'');
        $('#qos-service').text(d.adaptive_running ? 'Running' : 'Stopped');
        $('#qos-db').text(d.last_database_success);
        $('#qos-ha').toggle(d.ha_role==='backup');
        var tiles=$('#qos-line-tiles').empty();
        (d.lines||[]).forEach(function(l){
            tiles.append('<div class="qos-kpi content-box">'+safe(l.label)+' down / up<strong>'+safe(kbitText(l.down_kbit)+' / '+kbitText(l.up_kbit)+' Mbps')+'</strong></div>');
        });
        if(!(d.lines||[]).length){ tiles.append('<div class="qos-kpi content-box">Lines<strong>None configured</strong><a href="#settings" data-toggle="tab" class="qos-go-settings">Add a line in Settings</a></div>'); }
        Object.keys(d.category_status||{}).forEach(function(k){
            var v=d.category_status[k], el=$('#classifier-'+k);
            if(!el.length){return;}
            if(v==='active'){el.attr('class','label label-success').text('Active');}
            else if(v==='queue_ready'){el.attr('class','label label-info').text('Queue ready');}
            else {el.attr('class','label label-warning').text('No queue');}
        });
        $('#queue-body').html(rows(d.queues||[], ['number','description','weight','enabled']));
        $('#shaper-body').html((d.shaper_rules||[]).map(function(r){
            return '<tr><td>'+safe(r.sequence)+'</td><td>'+safe(r.interface_display||r.interface)+'</td><td>'+safe(r.direction)+'</td><td>'+safe(r.target)+'</td><td>'+safe(r.description)+'</td></tr>';
        }).join(''));
        var pbody=$('#policy-body').empty();
        (d.policy_rules||[]).forEach(function(p){
            var tr=$('<tr>').attr('data-uuid',p.uuid).data('policy',p);
            tr.append('<td>'+safe(p.interface_display||p.interface)+'</td><td>'+safe(p.protocol)+'</td><td>'+safe((p.source_not?'! ':'')+p.source)+'</td><td>'+safe((p.destination_not?'! ':'')+p.destination)+'</td><td>'+safe(p.gateway)+'</td><td>'+safe(p.description)+'</td>');
            tr.append('<td>'+(p.managed?'<span class="label label-info">Created here</span>':'<span class="label label-default">Existing rule</span>')+(p.enabled?'':' <span class="label label-default">Disabled</span>')+'</td>');
            tr.append($('<td class="qos-policy-actions">').append($('<button class="btn btn-xs btn-primary policy-rule-edit" type="button">Edit</button> <button class="btn btn-xs btn-danger policy-rule-remove" type="button">Remove</button>')));
            pbody.append(tr);
        });
        $('#db-body').html(Object.keys(d.database_counts||{}).map(function(k){
            var names=(PROVIDER_DOMAINS[k]||[]).join(', ')||'—';
            return '<tr><td>'+safe(k)+'<div class="qos-small">'+safe(names)+'</div></td><td>'+safe(d.database_counts[k])+'</td></tr>';
        }).join(''));
    });
}
function loadGateways(done){
    ajaxGet('/api/qos/status/gateways',{},function(d){ GATEWAYS=d.choices||[]; fillGatewaySelects(); if(done){done();} });
}
function loadLines(){
    ajaxGet('/api/qos/status/lines',{},function(d){
        LINES=(d.lines||[]).filter(function(l){return l.enabled;});
        var cards=$('#nettest-cards').empty();
        var targets=(d.nettest_targets||[]);
        targets.forEach(function(name){
            var l=LINES.filter(function(x){return x.name===name;})[0]||{label:name};
            cards.append(nettestCard(name, l.label));
        });
        if(targets.length>1){ cards.append(nettestCard('all','All lines')); }
        if(!targets.length){ cards.append('<div class="col-sm-12 text-muted">No line has network tests enabled (Settings &gt; Lines).</div>'); }
    });
}
function nettestCard(target,label){
    return '<div class="col-sm-3"><div class="content-box nettest-card" data-target="'+attr(target)+'"><h4>'+safe(label)+'</h4>'
        +'<button class="btn btn-primary btn-sm nettest-run" data-mode="bufferbloat" type="button">Bufferbloat</button> '
        +'<button class="btn btn-default btn-sm nettest-run" data-mode="speedtest" type="button">Speed test</button> '
        +'<button class="btn btn-default btn-sm nettest-run" data-mode="upload" type="button">Upload</button>'
        +'<div class="nettest-result">—</div></div></div>';
}
function loadPriorities(){
    ajaxGet('/api/qos/control/priorities',{},function(d){
        Object.keys(d.preferences||{}).forEach(function(k){ $('#priority-'+k).val(d.preferences[k]); });
        Object.keys(d.groups||{}).forEach(function(k){
            var g=d.groups[k];
            if(Number(g.weight)>0){ $('#priority-'+k).val(g.weight); }
            $('#queues-'+k).text(g.queues.length ? g.queues.join(', ') : 'none');
        });
    });
}
function priorityData(){ var d={}; $('.qos-priority-select').each(function(){ d[$(this).data('category')]=$(this).val(); }); return d; }
function loadDevices(){
    ajaxGet('/api/qos/control/devices',{},function(d){
        if(d.gateways){ GATEWAYS=d.gateways; fillGatewaySelects(); }
        var deviceSelect=$('#device-picker').empty();
        var policyDeviceSelect=$('#policy-device').empty();
        policyDeviceSelect.append('<option value="any">Any device (all LAN-side networks)</option>');
        (d.discovered||[]).forEach(function(dev){
            var label=dev.ip+(dev.hostname?(' — '+dev.hostname):'')+(dev.interface?(' ['+dev.interface+']'):'');
            deviceSelect.append('<option value="'+attr(dev.ip)+'">'+safe(label)+'</option>');
            policyDeviceSelect.append('<option value="'+attr(dev.ip)+'">'+safe(label)+'</option>');
        });
        var body=$('#devices-body').empty();
        (d.assigned||[]).forEach(function(a){
            var tr=$('<tr>').attr('data-ip',a.ip).attr('data-managed',a.managed?'1':'0');
            tr.append($('<td>').append($('<input type="checkbox" class="device-select">').val(a.ip)));
            tr.append('<td>'+safe(a.ip)+'</td><td>'+(a.hostname?safe(a.hostname):'<span class="text-muted">unknown</span>')+'</td>');
            var sel=$('<select class="form-control device-gw-select"></select>').html(gatewayOptions(a.gateway_choice,false));
            if(!GATEWAYS.some(function(g){return g.key===a.gateway_choice;})){ sel.append($('<option selected>').val(a.gateway_choice).text(a.gateway+' (current)')); }
            tr.append($('<td>').append(sel));
            tr.append('<td>'+(a.enabled?'<span class="label label-success">Enabled</span>':'<span class="label label-default">Disabled</span>')+' '+(a.managed?'<span class="label label-info">Created here</span>':'<span class="label label-default">Existing rule</span>')+'</td>');
            tr.append('<td>'+safe(a.description)+'</td>');
            tr.append($('<td>').append($('<button class="btn btn-xs btn-primary device-update" type="button">Update</button> <button class="btn btn-xs btn-danger device-remove" type="button">Remove</button>')));
            body.append(tr);
        });
        if(!(d.assigned||[]).length){ body.append('<tr><td colspan="7" class="text-muted">No device routes yet.</td></tr>'); }
    });
}
function loadPorts(){
    ajaxGet('/api/qos/status/ports',{},function(d){
        var fbody=$('#forwards-body').empty();
        (d.forwards||[]).forEach(function(f){
            fbody.append('<tr><td>'+safe(f.interface_display||f.interface)+'</td><td>'+safe(f.protocol)+'</td><td>'+safe(f.external_port)+'</td><td>'+safe(f.target+':'+f.internal_port)+'</td><td>'+safe(f.description)+'</td>'
                +'<td>'+(f.enabled?'<span class="label label-success">Enabled</span>':'<span class="label label-default">Disabled</span>')+'</td>'
                +'<td>'+(f.validated?'<span class="label label-success">Firewall rule found</span>':'<span class="label label-warning">No matching firewall rule</span>')+'</td></tr>');
        });
        var pbody=$('#port-policy-body').empty();
        (d.port_policies||[]).forEach(function(p){
            var tr=$('<tr>').attr('data-uuid',p.uuid);
            tr.append('<td>'+safe(p.interface_display||p.interface)+'</td><td>'+safe(p.protocol)+'</td><td>'+safe(p.dst_port)+'</td><td>'+safe(p.gateway)+'</td>');
            tr.append('<td>'+(p.enabled?'<span class="label label-success">Enabled</span>':'<span class="label label-default">Disabled</span>')+'</td>');
            tr.append($('<td>').append($('<button class="btn btn-xs btn-danger port-policy-remove" type="button">Remove</button>')));
            pbody.append(tr);
        });
    });
    ajaxGet('/api/qos/status/interfaces',{},function(d){
        var sel=$('#port-policy-iface').empty();
        (d.interfaces||[]).forEach(function(i){ sel.append('<option value="'+attr(i.name)+'">'+safe(i.label+' ('+i.name+')')+'</option>'); });
    });
}
var GRADE_CLASS={'A+':'label-success','A':'label-success','B':'label-info','C':'label-warning','D':'label-warning','F':'label-danger'};
function gradeBadge(g){ return g ? '<span class="label '+(GRADE_CLASS[g]||'label-default')+'">'+safe(g)+'</span>' : '<span class="label label-default">—</span>'; }
function resultSummary(mode,r){
    if(!r){ return '—'; }
    if(r.error){ return '<span class="text-danger">'+safe(r.error)+'</span>'; }
    if(mode==='speedtest'){ return '↓'+safe(r.download_mbps)+' Mbps &nbsp; ↑'+safe(r.upload_mbps)+' Mbps &nbsp; ping '+safe(r.ping_ms)+' ms'; }
    if(mode==='upload'){ return '↑'+safe(r.upload_mbps)+' Mbps, +'+safe(r.delta_ms)+' ms under load, '+safe(r.verdict); }
    return gradeBadge(r.grade)+' &nbsp;'+safe(r.baseline_ms)+'→'+safe(r.loaded_ms)+' ms (+'+safe(r.delta_ms)+') &nbsp;'+safe(r.speed_mbps)+' Mbps';
}
function nettestRowSummary(mode,row){
    if(row.members){
        return Object.keys(row.members).map(function(k){ return safe(k)+': '+resultSummary(mode,row.members[k]); }).join('<br>');
    }
    return resultSummary(mode,row.result);
}
function loadNettestHistory(){
    var mode=$('#nettest-history-mode').val()||'bufferbloat';
    ajaxGet('/api/qos/status/nettest_history',{mode:mode},function(d){
        var body=$('#nettest-history-body').empty();
        (d.history||[]).forEach(function(h){
            var tr=$('<tr>');
            tr.append('<td>'+safe(h.timestamp)+'</td><td>'+safe(h.target)+'</td>');
            tr.append($('<td>').html(nettestRowSummary(mode,h)));
            body.append(tr);
        });
    });
}
function loadProviderDomains(){ ajaxGet('/api/qos/status/provider_domains',{},function(d){ PROVIDER_DOMAINS=d.domains||{}; refreshQos(); }); }
function loadAdaptiveStatus(){
    ajaxGet('/api/qos/control/adaptive_status',{},function(d){
        var badge=$('#adaptive-mode-badge');
        if(d.enabled){ badge.attr('class','label label-success').text(d.running?'Enabled, running':'Enabled, not running'); $('#manual-rates-box').hide(); }
        else { badge.attr('class','label label-warning').text('Disabled (manual)'); $('#manual-rates-box').show(); }
        var body=$('#manual-rates-body').empty();
        (d.lines||[]).forEach(function(l){
            body.append('<tr><td>'+safe(l.label)+'</td>'
                +'<td><input type="number" class="form-control qos-rate" data-key="'+attr(l.name+'_down')+'" min="100" value="'+attr(l.down_kbit||'')+'"></td>'
                +'<td><input type="number" class="form-control qos-rate" data-key="'+attr(l.name+'_up')+'" min="100" value="'+attr(l.up_kbit||'')+'"></td></tr>');
        });
        if(!(d.lines||[]).length){ body.append('<tr><td colspan="3" class="text-muted">No line has both a download and an upload pipe (Settings &gt; Lines).</td></tr>'); }
    });
}
function loadOverflowStatus(){
    ajaxGet('/api/qos/status/overflow_status',{},function(d){
        var badge=$('#overflow-status-badge');
        if(!d.monitor_enabled){ badge.attr('class','label label-default').text('Disabled'); }
        else if(d.overflow_active){ badge.attr('class','label label-warning').text('Active: '+(d.moved_devices||[]).join(', ')+' moved'); }
        else { badge.attr('class','label label-success').text('Enabled, watching'); }
        var body=$('#overflow-log-body').empty();
        (d.recent||[]).forEach(function(line){
            var t=line.split(' ')[0], kv={};
            line.split(' ').slice(1).forEach(function(p){ var i=p.indexOf('='); if(i>0){ kv[p.slice(0,i)]=p.slice(i+1); } });
            if(kv.pct===undefined){ return; }
            body.append('<tr><td>'+safe(t)+'</td><td>'+safe(kv.pct)+'%</td><td>'+safe(kv.wewan_pct)+'%</td><td>'
                +(kv.moved&&kv.moved!=='-'?'<span class="label label-warning">'+safe(kv.moved)+'</span>':'<span class="label label-default">none</span>')+'</td></tr>');
        });
    });
}
function loadAliases(){
    ajaxGet('/api/qos/status/aliases',{},function(d){
        var dl=$('#alias-datalist').empty().append('<option value="any"></option>');
        (d.aliases||[]).forEach(function(a){ dl.append('<option value="'+attr(a.name)+'">'+safe(a.description||'')+'</option>'); });
    });
}
function loadLogs(){
    ajaxGet('/api/qos/status/logs',{limit:200},function(d){
        var body=$('#logs-body').empty();
        var srcLabel={gui:'Change',database:'Provider DB',overflow:'Overflow',adaptive:'Adaptive shaper',nettest:'Network test'};
        (d.entries||[]).forEach(function(e){
            body.append('<tr><td>'+safe(e.timestamp)+'</td><td>'+safe(srcLabel[e.source]||e.source)+'</td><td>'+safe(e.message)+'</td></tr>');
        });
        if(!(d.entries||[]).length){ body.append('<tr><td colspan="3">Nothing logged yet.</td></tr>'); }
    });
}
function loadBackups(){
    ajaxGet('/api/qos/status/backups',{},function(d){
        var body=$('#backups-body').empty();
        (d.backups||[]).forEach(function(b){
            var tr=$('<tr>').attr('data-filename',b.filename);
            var when=String(b.timestamp).replace(/^(\d{4})(\d{2})(\d{2})-(\d{2})(\d{2})(\d{2})$/,'$1-$2-$3 $4:$5:$6');
            tr.append('<td>'+safe(when)+'</td><td>'+safe(b.action)+'</td><td>'+safe((b.size_bytes/1024).toFixed(0)+' KB')+'</td>');
            tr.append($('<td>').append($('<button class="btn btn-xs btn-warning backup-restore" type="button">Restore</button>')));
            body.append(tr);
        });
        if(!(d.backups||[]).length){ body.append('<tr><td colspan="4">No backups yet. One is taken automatically before every change made on this page.</td></tr>'); }
    });
}
function loadScheduler(){
    ajaxGet('/api/qos/control/scheduler_status',{},function(d){
        var rowsEl=$('#scheduler-rows').empty();
        $('#scheduler-note').text((d.cake_installed?'':'CAKE (os-cake) is not installed, so only FQ-CoDel is available. ')+(d.kern_hz&&d.kern_hz<1000?'This firewall runs at '+d.kern_hz+' Hz; 1000 Hz is recommended for shaping on a VM (needs a reboot).':''));
        (d.links||[]).forEach(function(l){
            var sel=$('<select class="scheduler-choice form-control qos-inline"></select>').attr('data-link',l.id);
            sel.append($('<option value="fq_codel">FQ-CoDel</option>')).append($('<option value="cake">CAKE</option>').prop('disabled',!d.cake_installed));
            sel.val(l.selected);
            var btn=$('<button class="btn btn-primary btn-sm scheduler-apply" type="button">Apply</button>').attr('data-link',l.id);
            rowsEl.append($('<tr></tr>').append($('<td></td>').text(l.label)).append($('<td></td>').text(l.running_down+' / '+l.running_up)).append($('<td></td>').append(sel).append(' ').append(btn)));
        });
        if(!(d.links||[]).length){ rowsEl.append('<tr><td colspan="3" class="text-muted">No line has both a download and an upload pipe.</td></tr>'); }
    });
}
function reloadAll(){ loadGateways(function(){ loadDevices(); }); loadLines(); loadPorts(); loadPriorities(); loadAdaptiveStatus(); loadScheduler(); loadOverflowStatus(); loadBackups(); refreshQos(); }

$(document).ready(function(){
    reloadAll();
    loadAliases();
    loadProviderDomains();
    loadLogs();
    loadNettestHistory();
    setInterval(loadOverflowStatus,15000);
    setInterval(refreshQos,10000);
    $('#refresh-logs').click(loadLogs);
    $('#refresh-backups').click(loadBackups);
    $('#nettest-history-mode').change(loadNettestHistory);
    $(document).on('click','.qos-go-settings',function(){ $('a[href="#settings"]').tab('show'); });

    /* settings */
    mapDataToFormUI({'frm_general':'/api/qos/settings/get'}).done(function(){ formatTokenizersUI(); $('.selectpicker').selectpicker('refresh'); });
    $('#grid-lines').UIBootgrid({search:'/api/qos/settings/search_line',get:'/api/qos/settings/get_line/',set:'/api/qos/settings/set_line/',add:'/api/qos/settings/add_line/',del:'/api/qos/settings/del_line/',toggle:'/api/qos/settings/toggle_line/'});
    $('#grid-choices').UIBootgrid({search:'/api/qos/settings/search_choice',get:'/api/qos/settings/get_choice/',set:'/api/qos/settings/set_choice/',add:'/api/qos/settings/add_choice/',del:'/api/qos/settings/del_choice/'});
    $('#settings-apply').click(function(){
        var btn=$(this); btn.prop('disabled',true);
        saveFormToEndpoint('/api/qos/settings/set','frm_general',function(){
            ajaxCall('/api/qos/service/reconfigure',{},function(r){
                btn.prop('disabled',false);
                if(r.status!=='ok'){ BootstrapDialog.alert(r.message||'Apply failed'); }
                reloadAll();
            });
        }, true, function(){ btn.prop('disabled',false); });
    });

    $('#scheduler-rows').on('click','.scheduler-apply',function(){
        var id=$(this).attr('data-link'), choice=$('.scheduler-choice[data-link="'+id+'"]').val();
        BootstrapDialog.confirm({title:'Change scheduler?',message:'The shaper reloads, which can cause a brief pause.',callback:function(ok){
            if(!ok){return;}
            ajaxCall('/api/qos/control/set_scheduler',{link:id,scheduler:choice},function(r){ BootstrapDialog.alert(r.message||r.status); loadScheduler(); });
        }});
    });
    $('#adaptive-enable').click(function(){
        ajaxCall('/api/qos/control/set_adaptive_mode',{enabled:'1'},function(r){ if(r.status!=='ok'){ BootstrapDialog.alert(r.message||'Failed'); } loadAdaptiveStatus(); mapDataToFormUI({'frm_general':'/api/qos/settings/get'}); });
    });
    $('#adaptive-disable').click(function(){
        BootstrapDialog.confirm({title:'Disable adaptive mode?',message:'Line rates stay at their current values until you set them by hand or enable adaptive mode again.',callback:function(ok){
            if(!ok){return;}
            ajaxCall('/api/qos/control/set_adaptive_mode',{enabled:'0'},function(r){ if(r.status!=='ok'){ BootstrapDialog.alert(r.message||'Failed'); } loadAdaptiveStatus(); mapDataToFormUI({'frm_general':'/api/qos/settings/get'}); });
        }});
    });
    $('#apply-manual-rates').click(function(){
        var data={};
        $('.qos-rate').each(function(){ if($(this).val()!==''){ data[$(this).data('key')]=$(this).val(); } });
        ajaxCall('/api/qos/control/set_manual_rates',data,function(r){
            BootstrapDialog.alert(r.status==='ok'?'Rates applied.':(r.message||'Failed')); loadAdaptiveStatus(); refreshQos();
        });
    });
    $('#overflow-enable').click(function(){
        ajaxCall('/api/qos/control/set_overflow_monitor',{enabled:'1'},function(r){ if(r.status!=='ok'){ BootstrapDialog.alert(r.message||'Failed'); } loadOverflowStatus(); });
    });
    $('#overflow-disable').click(function(){
        ajaxCall('/api/qos/control/set_overflow_monitor',{enabled:'0'},function(r){ if(r.status!=='ok'){ BootstrapDialog.alert(r.message||'Failed'); } loadOverflowStatus(); });
    });

    /* device routing */
    function deviceResult(r, verb){
        if(r.status!=='ok'){ BootstrapDialog.alert(r.message||(verb+' failed')); return; }
        BootstrapDialog.alert(verb+' '+(r.ip||'')+' → '+(r.gateway||'')+(r.nat_warning?('\n\n'+r.nat_warning):''));
        loadDevices(); refreshQos();
    }
    $('#assign-device').click(function(){
        var ip=$('#device-picker').val();
        if(!ip){ BootstrapDialog.alert('No device selected.'); return; }
        ajaxCall('/api/qos/control/assign_device',{ip:ip,gateway_choice:$('#new-device-gw').val()},function(r){ deviceResult(r,'Assigned'); });
    });
    $(document).on('click','.device-update',function(){
        var tr=$(this).closest('tr');
        ajaxCall('/api/qos/control/assign_device',{ip:tr.data('ip'),gateway_choice:tr.find('.device-gw-select').val()},function(r){ deviceResult(r,'Updated'); });
    });
    $(document).on('click','.device-remove',function(){
        var tr=$(this).closest('tr'), ip=tr.data('ip'), managed=tr.data('managed')==1;
        var msg=managed ? 'Remove the gateway assignment for '+ip+'? It falls back to normal routing.'
            : 'This rule for '+ip+' was not created here. It will be disabled (not deleted), so it can be enabled again later. Continue?';
        BootstrapDialog.confirm({title:'Remove device route?',message:msg,callback:function(ok){
            if(!ok){return;}
            ajaxCall('/api/qos/control/remove_device',{ip:ip},function(r){ if(r.status!=='ok'){ BootstrapDialog.alert(r.message||'Remove failed'); } loadDevices(); refreshQos(); });
        }});
    });
    function updateBulkBar(){ var n=$('.device-select:checked').length; $('#bulk-device-count').text(n+' selected'); $('#bulk-device-bar').css('display',n>0?'flex':'none'); }
    $('#device-select-all').change(function(){ $('.device-select').prop('checked',$(this).is(':checked')); updateBulkBar(); });
    $(document).on('change','.device-select',function(){ if(!$(this).is(':checked')){ $('#device-select-all').prop('checked',false); } updateBulkBar(); });
    $('#bulk-device-apply').click(function(){
        var ips=$('.device-select:checked').map(function(){return $(this).val();}).get();
        if(!ips.length){ return; }
        $('#bulk-device-status').text('Applying…');
        ajaxCall('/api/qos/control/bulk_assign_device',{ips:ips.join(','),gateway_choice:$('#bulk-device-gw').val()},function(r){
            $('#bulk-device-status').text('');
            if(r.status!=='ok'){ BootstrapDialog.alert(r.message||'Bulk apply failed'); return; }
            var failed=(r.results||[]).filter(function(x){return !x.ok;});
            BootstrapDialog.alert('Updated '+(ips.length-failed.length)+' device(s) in one reload.'+(failed.length?'\n\nFailed: '+failed.map(function(x){return x.ip+' ('+x.message+')';}).join(', '):''));
            $('#device-select-all').prop('checked',false); loadDevices(); refreshQos();
        });
    });

    /* backups */
    $(document).on('click','.backup-restore',function(){
        var filename=$(this).closest('tr').data('filename');
        BootstrapDialog.confirm({title:'Restore this backup?',message:'This rolls the ENTIRE firewall configuration back to this point, not only the QoS settings. The current configuration is backed up first, so this can be undone. Continue?',callback:function(ok){
            if(!ok){return;}
            ajaxCall('/api/qos/control/restore_backup',{filename:filename},function(r){
                BootstrapDialog.alert(r.status==='ok'?'Restored from '+r.restored_from+'. The configuration before the restore was saved first.':(r.message||'Restore failed'));
                reloadAll();
            });
        }});
    });

    /* policies */
    $('#add-policy-rule').click(function(){
        var data={ip:$('#policy-device').val(),destination:$('#policy-destination').val().trim()||'any',protocol:$('#policy-protocol').val(),gateway_choice:$('#policy-gateway').val(),action:$('#policy-action').val()};
        if(!data.ip){ BootstrapDialog.alert('No device selected.'); return; }
        ajaxCall('/api/qos/control/add_policy_rule',data,function(r){
            if(r.status==='ok'){ BootstrapDialog.alert('Added: '+r.action+' '+r.ip+' → '+r.destination+' ('+r.protocol+') via '+r.gateway+'.'); refreshQos(); }
            else { BootstrapDialog.alert(r.message||'Add failed'); }
        });
    });
    $(document).on('click','.policy-rule-edit',function(){
        var p=$(this).closest('tr').data('policy');
        var selected=(p.interface||'').split(',');
        var ifaceOptions=POLICY_INTERFACES.map(function(i){ return '<option value="'+attr(i.name)+'"'+(selected.indexOf(i.name)!==-1?' selected':'')+'>'+safe(i.label)+'</option>'; }).join('');
        var gwOptions='<option value="">Default (no override)</option>';
        var known=false;
        GATEWAYS.forEach(function(g){ var sel=(p.gateway===g.gateway); known=known||sel; gwOptions+='<option value="'+attr(g.key)+'"'+(sel?' selected':'')+'>'+safe(g.label)+'</option>'; });
        if(p.gateway && !known){ gwOptions+='<option value="'+attr(p.gateway)+'" selected>'+safe(p.gateway+' (current)')+'</option>'; }
        var html='<div class="policy-edit-grid">'
            +'<label class="policy-edit-wide"><input id="edit-policy-enabled" type="checkbox"'+(p.enabled?' checked':'')+'> Enabled</label>'
            +'<label>Action<select id="edit-policy-action" class="form-control"><option value="pass">Pass</option><option value="block">Block</option><option value="reject">Reject</option></select></label>'
            +'<label>Protocol<select id="edit-policy-protocol" class="form-control"><option value="any">Any</option><option value="tcp">TCP</option><option value="udp">UDP</option><option value="tcp/udp">TCP/UDP</option><option value="icmp">ICMP</option><option value="icmp6">ICMPv6</option></select></label>'
            +'<label class="policy-edit-wide">Interfaces<select id="edit-policy-interfaces" class="form-control" multiple size="6">'+ifaceOptions+'</select><small>Use Ctrl/Cmd to select more than one.</small></label>'
            +'<label>Source<input id="edit-policy-source" class="form-control" value="'+attr(p.source)+'"><span><input id="edit-policy-source-not" type="checkbox"'+(p.source_not?' checked':'')+'> Invert source</span></label>'
            +'<label>Source port<input id="edit-policy-source-port" class="form-control" value="'+attr(p.source_port||'')+'" placeholder="any / port / alias"></label>'
            +'<label>Destination<input id="edit-policy-destination" class="form-control" list="alias-datalist" value="'+attr(p.destination)+'"><span><input id="edit-policy-destination-not" type="checkbox"'+(p.destination_not?' checked':'')+'> Invert destination</span></label>'
            +'<label>Destination port<input id="edit-policy-destination-port" class="form-control" value="'+attr(p.destination_port||'')+'" placeholder="any / port / alias"></label>'
            +'<label>Gateway<select id="edit-policy-gateway" class="form-control">'+gwOptions+'</select></label>'
            +'<label>Sequence<input id="edit-policy-sequence" type="number" min="0" max="99999" class="form-control" value="'+attr(p.sequence||'1')+'"></label>'
            +'</div>';
        var dialog=BootstrapDialog.show({title:'Edit policy',message:$(html),buttons:[
            {label:'Cancel',action:function(d){d.close();}},
            {label:'Save changes',cssClass:'btn-primary',action:function(d){
                var data={uuid:p.uuid,enabled:$('#edit-policy-enabled').is(':checked')?'1':'0',interfaces:($('#edit-policy-interfaces').val()||[]).join(','),action:$('#edit-policy-action').val(),protocol:$('#edit-policy-protocol').val(),source:$('#edit-policy-source').val().trim()||'any',source_not:$('#edit-policy-source-not').is(':checked')?'1':'0',source_port:$('#edit-policy-source-port').val().trim(),destination:$('#edit-policy-destination').val().trim()||'any',destination_not:$('#edit-policy-destination-not').is(':checked')?'1':'0',destination_port:$('#edit-policy-destination-port').val().trim(),gateway:$('#edit-policy-gateway').val(),sequence:$('#edit-policy-sequence').val()};
                if(!data.interfaces){ BootstrapDialog.alert('Select at least one interface.'); return; }
                d.enableButtons(false);
                ajaxCall('/api/qos/control/update_policy_rule',data,function(r){
                    if(r.status==='ok'){ d.close(); refreshQos(); loadBackups(); }
                    else { d.enableButtons(true); BootstrapDialog.alert(r.message||'Update failed'); }
                });
            }}
        ]});
        dialog.getModalBody().find('#edit-policy-action').val(p.action||'pass');
        dialog.getModalBody().find('#edit-policy-protocol').val(p.protocol||'any');
    });
    $(document).on('click','.policy-rule-remove',function(){
        var uuid=$(this).closest('tr').data('uuid');
        BootstrapDialog.confirm({title:'Remove policy rule?',message:'Rules created here are deleted; other rules are disabled (not deleted) so they can be enabled again.',callback:function(ok){
            if(!ok){return;}
            ajaxCall('/api/qos/control/remove_policy_rule',{uuid:uuid},function(r){ if(r.status!=='ok'){ BootstrapDialog.alert(r.message||'Remove failed'); } refreshQos(); });
        }});
    });

    /* ports */
    $('#add-port-policy').click(function(){
        var data={interface:$('#port-policy-iface').val(),protocol:$('#port-policy-proto').val(),port:$('#port-policy-port').val().trim(),gateway_choice:$('#port-policy-gw').val()};
        if(!data.port){ BootstrapDialog.alert('Enter a port, a range (for example 6881-6999) or a comma list.'); return; }
        ajaxCall('/api/qos/control/add_port_policy',data,function(r){
            if(r.status==='ok'){ BootstrapDialog.alert('Added '+r.protocol+'/'+r.port+' on '+r.interface+' → '+r.gateway+'.'); loadPorts(); }
            else { BootstrapDialog.alert(r.message||'Add failed'); }
        });
    });
    $(document).on('click','.port-policy-remove',function(){
        var uuid=$(this).closest('tr').data('uuid');
        BootstrapDialog.confirm({title:'Remove port policy?',message:'Remove this protocol/port routing policy?',callback:function(ok){
            if(!ok){return;}
            ajaxCall('/api/qos/control/remove_port_policy',{uuid:uuid},function(r){ if(r.status!=='ok'){ BootstrapDialog.alert(r.message||'Remove failed'); } loadPorts(); });
        }});
    });

    /* network tests */
    $(document).on('click','.nettest-run',function(){
        var btn=$(this), card=btn.closest('.nettest-card'), target=card.data('target'), mode=btn.data('mode');
        var all=card.find('.nettest-run').prop('disabled',true), label=btn.text();
        btn.text('Running…');
        ajaxCall('/api/qos/control/run_nettest',{target:target,mode:mode},function(r){
            all.prop('disabled',false); btn.text(label);
            if(r.status!=='ok'){ BootstrapDialog.alert(r.message||'Test failed'); return; }
            card.find('.nettest-result').html(nettestRowSummary(mode,r));
            loadNettestHistory();
        });
    });

    /* priorities */
    $('#preview-priorities').click(function(){
        ajaxCall('/api/qos/control/preview_priorities',priorityData(),function(d){
            if(d.status!=='ok'){ BootstrapDialog.alert(d.message||'Validation failed'); return; }
            var parts=d.changes.map(function(x){ return safe(x.category)+': '+safe(x.from)+' → '+safe(x.to); });
            if(d.pending_profile_changes.length){ parts.push('Saved without a queue: '+safe(d.pending_profile_changes.join(', '))); }
            if(!parts.length){ BootstrapDialog.alert('No changes.'); return; }
            BootstrapDialog.confirm({title:'Apply priority changes?',message:parts.join('<br>')+'<br><br>A backup is created before the shaper reloads.',callback:function(ok){
                if(!ok){ return; }
                ajaxCall('/api/qos/control/apply_priorities',priorityData(),function(r){
                    BootstrapDialog.alert(r.status==='ok'?'Saved and verified.':(r.message||'Apply failed')); loadPriorities(); refreshQos();
                });
            }});
        });
    });
    $('#update-database').click(function(){
        var btn=$(this).prop('disabled',true);
        ajaxCall('/api/qos/control/update_database',{},function(r){ btn.prop('disabled',false); refreshQos(); BootstrapDialog.alert(r.output||'Provider database update finished.'); });
    });
});
</script>
<style>
.qos-kpis{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:12px;margin-bottom:15px}.qos-kpi{padding:14px;color:inherit}.qos-kpi strong{font-size:20px;display:block;margin-top:5px;color:inherit}
.qos-note{padding:10px;margin-bottom:14px;border-left:4px solid #f0ad4e;color:inherit}.qos-small{font-size:11px;opacity:.75;margin-top:3px;max-width:520px}
.qos-inline{width:auto;display:inline-block}.nettest-card{padding:12px;margin-bottom:12px}.nettest-result{margin-top:10px}
.qos-bar{margin-bottom:12px;display:flex;align-items:center;gap:8px;flex-wrap:wrap}.qos-bar .form-control{width:auto;max-width:100%}
.qos-rules{table-layout:fixed;width:100%}.qos-rules td,.qos-rules th{white-space:normal!important;overflow-wrap:anywhere;vertical-align:top}
.qos-policy-table{width:100%;table-layout:fixed}.qos-policy-table th,.qos-policy-table td{white-space:normal!important;overflow-wrap:anywhere;vertical-align:top}.qos-policy-actions{display:flex;gap:4px;flex-wrap:wrap}
.policy-edit-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px}.policy-edit-grid label{display:flex;flex-direction:column;gap:5px}.policy-edit-grid .policy-edit-wide{grid-column:1/-1}.policy-edit-grid small{font-weight:normal;opacity:.75}
</style>

<div id="qos-ha" class="alert alert-warning" style="display:none">This firewall is the CARP backup. Changes made here are replaced by the next configuration sync from the master; make them on the master.</div>
<div class="qos-note"><b>Guarded changes:</b> every change on this page is backed up first and checked after it is applied. <span id="qos-mode"></span></div>
<div class="qos-kpis"><div class="qos-kpi content-box">Adaptive shaper<strong id="qos-service">Loading…</strong></div><div class="qos-kpi content-box">Provider database<strong id="qos-db">Loading…</strong></div><div id="qos-line-tiles" style="display:contents"></div></div>

<ul class="nav nav-tabs" role="tablist">
 <li class="active"><a href="#priorities" data-toggle="tab">Priorities</a></li>
 <li><a href="#policies" data-toggle="tab">Policies</a></li>
 <li><a href="#adaptive" data-toggle="tab">Adaptive &amp; tests</a></li>
 <li><a href="#devices" data-toggle="tab">Device routing</a></li>
 <li><a href="#ports" data-toggle="tab">Ports &amp; inbound</a></li>
 <li><a href="#database" data-toggle="tab">Provider database</a></li>
 <li><a href="#backups" data-toggle="tab">Backups</a></li>
 <li><a href="#logs" data-toggle="tab">Logs</a></li>
 <li><a href="#settings" data-toggle="tab">Settings</a></li>
</ul>
<div class="tab-content content-box">
 <div id="priorities" class="tab-pane fade in active">
  <h3>Traffic priorities</h3>
  <p>Priority changes the share each category gets while a line is congested; it is not a speed cap. Each category sets the weight of its shaper queues (Settings &gt; Priority queues, or queues whose description contains <code>QOS_&lt;CATEGORY&gt;_</code>).</p>
  <div class="table-responsive"><table class="table table-striped"><thead><tr><th>Category</th><th>Priority</th><th>Queues</th><th>Classifier</th></tr></thead><tbody>
  {% set categories = [
      ['dns_ack','DNS &amp; TCP ACK','DNS lookups and TCP acknowledgements, so nothing feels sluggish.',150],
      ['browsing','Interactive browsing','General web browsing.',100],
      ['streaming','Video streaming','Netflix, YouTube, Disney+, Prime Video, Twitch and similar (provider database).',100],
      ['gaming','Gaming','Console and PC gaming platforms.',60],
      ['voip','VoIP &amp; calls','Voice calls: Zoom, Teams, WhatsApp, Discord, Webex.',40],
      ['video_calls','Video conferencing','Video meetings, kept as its own tier.',100],
      ['social','Social &amp; messaging','Social networks and messengers.',60],
      ['downloads','Downloads &amp; updates','Operating system and app updates, large downloads.',40],
      ['cloud_backup','Cloud backup &amp; sync','iCloud, Dropbox, Google Drive, OneDrive.',40],
      ['bulk_p2p','P2P &amp; bulk traffic','BitTorrent and other bulk transfers.',20],
      ['default_traffic','Default / unclassified','Everything else (saved as a preference).',60]
  ] %}
  {% for c in categories %}
  <tr><td>{{ c[1] }} <i class="fa fa-info-circle" title="{{ c[2] }}"></i></td>
   <td><select id="priority-{{ c[0] }}" data-category="{{ c[0] }}" class="form-control qos-priority-select">
     <option value="150">Highest</option><option value="100">High</option><option value="60">Normal</option><option value="40">Low</option><option value="20">Very low</option>
   </select></td>
   <td><span id="queues-{{ c[0] }}" class="text-muted">{% if c[0] == 'default_traffic' %}base queue{% endif %}</span></td>
   <td>{% if c[0] != 'default_traffic' %}<span id="classifier-{{ c[0] }}" class="label label-default">…</span>{% endif %}</td></tr>
  {% endfor %}
  </tbody></table></div>
  <button id="preview-priorities" class="btn btn-primary" type="button"><i class="fa fa-search"></i> Preview &amp; apply</button>
  <hr><h3>Shaper queues</h3>
  <div class="table-responsive"><table class="table table-striped"><thead><tr><th>Number</th><th>Description</th><th>Weight</th><th>Enabled</th></tr></thead><tbody id="queue-body"></tbody></table></div>
  <h3>Shaper rules</h3>
  <table class="table table-striped qos-rules"><thead><tr><th style="width:7%">Order</th><th style="width:13%">Interface</th><th style="width:10%">Direction</th><th style="width:10%">Target</th><th>Description</th></tr></thead><tbody id="shaper-body"></tbody></table>
 </div>

 <div id="policies" class="tab-pane fade">
  <h3>Traffic &amp; routing policies</h3>
  <p>Pass, block, reject or route traffic from one device (or every LAN-side device) to a destination through a chosen gateway.</p>
  <div class="qos-bar">
   <select id="policy-device" class="form-control" style="min-width:240px"></select>
   <input id="policy-destination" type="text" class="form-control" list="alias-datalist" placeholder="any / alias / CIDR" value="any">
   <datalist id="alias-datalist"><option value="any"></option></datalist>
   <select id="policy-protocol" class="form-control"><option value="any">Any</option><option value="tcp">TCP</option><option value="udp">UDP</option><option value="tcp/udp">TCP/UDP</option></select>
   <select id="policy-action" class="form-control"><option value="pass">Pass</option><option value="block">Block</option><option value="reject">Reject</option></select>
   <select id="policy-gateway" class="form-control qos-gw-select" data-default="1"><option value="default">Default (no override)</option></select>
   <button id="add-policy-rule" class="btn btn-primary" type="button"><i class="fa fa-plus"></i> Add policy</button>
  </div>
  <table class="table table-striped qos-policy-table"><thead><tr><th>Interface</th><th style="width:7%">Protocol</th><th>Source</th><th>Destination</th><th>Gateway</th><th style="width:22%">Description</th><th>Origin</th><th>Actions</th></tr></thead><tbody id="policy-body"></tbody></table>
 </div>

 <div id="adaptive" class="tab-pane fade">
  <h3>Adaptive shaping &amp; tests</h3>
  <div class="content-box" style="padding:12px;margin-bottom:15px">
   <h4>Scheduler</h4>
   <p>FQ-CoDel is the standard choice. CAKE (the os-cake plugin) can keep latency lower and shares bandwidth per device. Switching reloads the shaper.</p>
   <p id="scheduler-note" class="text-muted"></p>
   <div class="table-responsive"><table class="table table-striped"><thead><tr><th>Line</th><th>Running now (down / up)</th><th>Use</th></tr></thead><tbody id="scheduler-rows"></tbody></table></div>
  </div>
  <div class="content-box" style="padding:12px;margin-bottom:15px">
   <h4>Adaptive mode <span id="adaptive-mode-badge" class="label label-default">—</span></h4>
   <p>When enabled, the rate of every line marked "adaptive" follows live latency between its minimum and maximum. Disable it to set fixed rates below.</p>
   <button id="adaptive-enable" class="btn btn-success btn-sm" type="button">Enable</button>
   <button id="adaptive-disable" class="btn btn-danger btn-sm" type="button">Disable</button>
   <div id="manual-rates-box" style="margin-top:12px;display:none">
    <div class="table-responsive"><table class="table table-striped"><thead><tr><th>Line</th><th>Download (Kbit/s)</th><th>Upload (Kbit/s)</th></tr></thead><tbody id="manual-rates-body"></tbody></table></div>
    <button id="apply-manual-rates" class="btn btn-primary btn-sm" type="button">Apply rates</button>
   </div>
  </div>
  <div class="content-box" style="padding:12px;margin-bottom:15px">
   <h4>Device-level overflow <span id="overflow-status-badge" class="label label-default">—</span></h4>
   <p>When the watched line stays saturated and the overflow line has room, the <b>heaviest device moves to the overflow gateway as a whole</b>: all its connections reconnect together (a short rebuffer, never one device on two public addresses). At most one device moves per cool-down period and a moved device returns after it has been idle. The firewall, gateway next hops and devices pinned to another gateway are never moved. Configure it under Settings.</p>
   <button id="overflow-enable" class="btn btn-success btn-sm" type="button">Enable</button>
   <button id="overflow-disable" class="btn btn-danger btn-sm" type="button">Disable</button>
   <div style="margin-top:10px"><b>Recent activity:</b></div>
   <div class="table-responsive"><table class="table table-striped"><thead><tr><th>Time</th><th>Watched line load</th><th>Overflow line load</th><th>Moved devices</th></tr></thead><tbody id="overflow-log-body"></tbody></table></div>
  </div>
  <h4>Network tests</h4>
  <p>Bufferbloat measures how much latency rises under load; speed test measures download and upload; upload compares the raw upload with the line's adaptive maximum. Test traffic is pinned to the tested line with temporary host routes. Speed tests use real data and are rate-limited (Settings).</p>
  <div class="row" id="nettest-cards"></div>
  <hr><h4>Test history</h4>
  <div class="qos-bar"><span>Show:</span><select id="nettest-history-mode" class="form-control input-sm"><option value="bufferbloat">Bufferbloat</option><option value="speedtest">Speed test</option><option value="upload">Upload</option></select></div>
  <div class="table-responsive"><table class="table table-striped"><thead><tr><th>Time</th><th>Target</th><th>Result</th></tr></thead><tbody id="nettest-history-body"></tbody></table></div>
 </div>

 <div id="devices" class="tab-pane fade">
  <h3>Device routing</h3>
  <p>Send all internet traffic of one device out a chosen gateway or gateway group. Local networks (the local networks alias in Settings) stay local.</p>
  <div class="qos-bar">
   <select id="device-picker" class="form-control" style="min-width:240px"></select>
   <select id="new-device-gw" class="form-control qos-gw-select"></select>
   <button id="assign-device" class="btn btn-primary" type="button"><i class="fa fa-plus"></i> Assign</button>
  </div>
  <div id="bulk-device-bar" class="well well-sm qos-bar" style="display:none">
   <span id="bulk-device-count" style="font-weight:bold">0 selected</span>
   <select id="bulk-device-gw" class="form-control qos-gw-select"></select>
   <button id="bulk-device-apply" class="btn btn-primary" type="button"><i class="fa fa-check"></i> Apply to selected</button>
   <span id="bulk-device-status"></span>
  </div>
  <div class="table-responsive"><table class="table table-striped"><thead><tr><th><input type="checkbox" id="device-select-all"></th><th>Device IP</th><th>Name</th><th>Gateway</th><th>Status</th><th>Description</th><th>Actions</th></tr></thead><tbody id="devices-body"></tbody></table></div>
 </div>

 <div id="ports" class="tab-pane fade">
  <h3>Ports &amp; inbound</h3>
  <h4>Inbound port forwards</h4><p>Port forwards, with a check for a matching firewall pass rule.</p>
  <div class="table-responsive"><table class="table table-striped"><thead><tr><th>Interface</th><th>Protocol</th><th>External port</th><th>Forwards to</th><th>Description</th><th>Status</th><th>Firewall rule</th></tr></thead><tbody id="forwards-body"></tbody></table></div>
  <hr><h4>Protocol / port routing policies</h4><p>Send traffic for a protocol and port (or range) on one network out a chosen gateway.</p>
  <div class="qos-bar">
   <select id="port-policy-iface" class="form-control"></select>
   <select id="port-policy-proto" class="form-control"><option value="tcp">TCP</option><option value="udp">UDP</option><option value="tcp/udp">TCP/UDP</option></select>
   <input id="port-policy-port" type="text" class="form-control" style="max-width:200px" placeholder="443 or 6881-6999">
   <select id="port-policy-gw" class="form-control qos-gw-select"></select>
   <button id="add-port-policy" class="btn btn-primary" type="button"><i class="fa fa-plus"></i> Add policy</button>
  </div>
  <div class="table-responsive"><table class="table table-striped"><thead><tr><th>Interface</th><th>Protocol</th><th>Port</th><th>Gateway</th><th>Status</th><th>Actions</th></tr></thead><tbody id="port-policy-body"></tbody></table></div>
 </div>

 <div id="database" class="tab-pane fade">
  <h3>Provider database</h3>
  <p>Addresses of well-known providers per category, resolved from domain lists through this firewall's resolver. Shaper rules described as <code>QOS GUI: &lt;CATEGORY&gt; provider download</code> or <code>… upload</code> receive them automatically.</p>
  <button id="update-database" class="btn btn-primary" type="button"><i class="fa fa-refresh"></i> Update now</button>
  <table class="table table-striped"><thead><tr><th>Category</th><th>Addresses</th></tr></thead><tbody id="db-body"></tbody></table>
 </div>

 <div id="backups" class="tab-pane fade">
  <h3>Backups</h3>
  <p>Every change made here backs up the full firewall configuration first (kept in <code>/conf/qos-backups</code>). Restoring rolls the whole configuration back to that point, after backing up the current one.</p>
  <button id="refresh-backups" class="btn btn-default" type="button"><i class="fa fa-refresh"></i> Refresh</button>
  <div class="table-responsive"><table class="table table-striped"><thead><tr><th>Time</th><th>Before</th><th>Size</th><th>Actions</th></tr></thead><tbody id="backups-body"></tbody></table></div>
 </div>

 <div id="logs" class="tab-pane fade">
  <h3>Log</h3>
  <p>Changes made through this page or its API, adaptive shaper adjustments, overflow moves, network tests and provider database refreshes.</p>
  <button id="refresh-logs" class="btn btn-default" type="button"><i class="fa fa-refresh"></i> Refresh</button>
  <div class="table-responsive"><table class="table table-striped"><thead><tr><th>Time</th><th>Source</th><th>Entry</th></tr></thead><tbody id="logs-body"></tbody></table></div>
 </div>

 <div id="settings" class="tab-pane fade">
  <h3>Lines</h3>
  <p>An internet line is a gateway plus, optionally, the download and upload shaper pipes that limit it. Create the pipes under Firewall &gt; Shaper first.</p>
  <table id="grid-lines" class="table table-condensed table-hover table-striped" data-editDialog="dialogLine">
   <thead><tr>
    <th data-column-id="uuid" data-type="string" data-identifier="true" data-visible="false">ID</th>
    <th data-column-id="enabled" data-width="6em" data-type="string" data-formatter="rowtoggle">Enabled</th>
    <th data-column-id="name" data-type="string">Name</th>
    <th data-column-id="description" data-type="string">Description</th>
    <th data-column-id="gateway" data-type="string">Gateway</th>
    <th data-column-id="adaptive" data-type="boolean" data-formatter="boolean">Adaptive</th>
    <th data-column-id="commands" data-width="7em" data-formatter="commands" data-sortable="false">Commands</th>
   </tr></thead>
   <tbody></tbody>
   <tfoot><tr><td></td><td><button data-action="add" type="button" class="btn btn-xs btn-primary"><span class="fa fa-fw fa-plus"></span></button></td></tr></tfoot>
  </table>
  <h3>Gateway choices</h3>
  <p>Optional. Without entries every gateway and gateway group is offered, keyed by its lower-cased name. Add entries to offer only some of them, under short keys of your choice (API clients use these keys).</p>
  <table id="grid-choices" class="table table-condensed table-hover table-striped" data-editDialog="dialogChoice">
   <thead><tr>
    <th data-column-id="uuid" data-type="string" data-identifier="true" data-visible="false">ID</th>
    <th data-column-id="key" data-type="string">Key</th>
    <th data-column-id="gateway" data-type="string">Gateway or group</th>
    <th data-column-id="label" data-type="string">Label</th>
    <th data-column-id="commands" data-width="7em" data-formatter="commands" data-sortable="false">Commands</th>
   </tr></thead>
   <tbody></tbody>
   <tfoot><tr><td></td><td><button data-action="add" type="button" class="btn btn-xs btn-primary"><span class="fa fa-fw fa-plus"></span></button></td></tr></tfoot>
  </table>
  <hr>
  {{ partial("layout_partials/base_form",['fields':generalForm,'id':'frm_general'])}}
  <div class="col-md-12" style="margin:12px 0">
   <button class="btn btn-primary" id="settings-apply" type="button"><b>Save and apply</b></button>
  </div>
 </div>
</div>

{{ partial("layout_partials/base_dialog",['fields':lineForm,'id':'dialogLine','label':'Line'])}}
{{ partial("layout_partials/base_dialog",['fields':choiceForm,'id':'dialogChoice','label':'Gateway choice'])}}
