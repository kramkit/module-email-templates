define(["./tools","./navigation","mage/translate"],function(ui,nav,$t) {
    'use strict';
    const {escape:e,button:btn,field,check,option,t}=ui;
    return function({state,api,root,modal,dialog,edit,dirty,selection,click,run,tell,admin}) {
        const get=selector=>dialog.querySelector(selector);
        async function presence() {
            if (!root.isConnected) {clearInterval(timer); return;}
            const doc=state.doc;
            if (document.hidden || !doc?.id || !state.can.team || dialog.open || root.hasAttribute('aria-busy')) return;
            try {
                const update=await api('team_presence',selection(doc));
                const button=root.querySelector('[data-act=team-board]');
                if (state.doc!==doc || !button) return;
                const changed=update.version>doc.version;
                button.textContent=[$t('Team'),update.editors.length?update.editors.length+' '+$t('also editing'):'',
                    update.open?update.open+' '+$t('open'):'',changed? $t('New revision'):''].filter(Boolean).join(' · ');
                button.classList.toggle('ke-attention',changed);
            } catch (_) { /* A collaborator can still use the board manually. */ }
        }
        const timer=state.can.team ? setInterval(presence,30000) : 0;
        async function board() {
            const doc=state.doc;
            if (!doc?.id || state.inline) throw new Error($t('Save the new design and finish inline editing first.'));
            const current=selection(doc), data=await api('team_board',current);
            const behind=data.version>doc.version;
            const names=new Map((data.people || []).map(person=>[+person.id,person.name]));
            const name=id=>names.get(+id) || '#'+Number(id);
            const members=data.editors.map(name).join(', ');
            const searchable=Array.isArray(data.assignees);
            const choices=(people,selected='')=>option('',$t('Unassigned'),selected)+people.map(person=>
                option(person.id,person.name?person.name+' (#'+Number(person.id)+')':name(person.id),selected)).join('');
            const status=results=>results.more_assignees
                ? $t('More teammates are available. Search by name to narrow the list.')
                : results.assignees.length ? '' : $t('No matching teammates.');
            const picker=searchable
                ? field('Find a teammate by name','assignee-search','','search','maxlength="128"')+
                    btn('team-find','Search teammates','ke-quiet')+
                    `<p data-team-search-status role="status">${e(status(data))}</p>
                    <label class="ke-field"><span>${t('Assign to (optional)')}</span>
                    <select data-field="assignee">${choices(data.assignees)}</select></label>`
                : field('Assign to admin ID (optional)','assignee','','number','min="1" list="ke-team-members"')+
                    '<datalist id="ke-team-members">'+[admin,...data.editors].map(id=>
                        option(Number(id),'','')).join('')+'</datalist>';
            const note=n=>`<article class="ke-op-item">
                <small>${e(name(n.author))} · v${+n.revision} · ${e(nav.stamp(n.created_at))} ${e(nav.zone)}
                ${n.assignee?' · '+t('Assigned to')+' '+e(name(n.assignee)):''}
                ${n.closed_by?' · '+t('Resolved by')+' '+e(name(n.closed_by)):''}</small>
                <div class="ke-team-note">${e(n.body)}</div><div class="ke-actions">
                ${btn('team-toggle',n.closed_by?'Reopen':'Resolve','ke-quiet',n.note_id)}
                ${n.anchor!=='' && +n.revision===doc.version && !dirty()?btn('locate','Go to block','ke-quiet',n.anchor):''}
                </div></article>`;
            modal('Team workspace',`<p>${t('You')} · ${e(name(admin))} · ${t('Other active editors')} ${e(members || $t('None'))}</p>
                ${behind?`<p class="ke-attention">${t('A newer revision is available. Review a merged draft before saving.')}</p>
                ${btn('team-sync',dirty()?'Merge independent edits':'Load latest revision')}`:
                field('Comment or task','body','','area','maxlength="1600"')+
                picker+
                (!dirty()?check('Link to selected block','anchor',true):'')+
                btn('team-add','Post to team','ke-primary')}
                <h3>${data.open} ${t('open')}</h3>
                ${data.notes.map(note).join('') || t('No discussion yet.')}`);
            const bind=(name,fn)=>dialog.querySelectorAll(`[data-act="${name}"]`).forEach(button=>{
                button.onclick=event=>{event.stopPropagation();run(()=>fn(button.dataset.value));};
            });
            bind('team-find',async ()=>{
                const search=get('[data-field=assignee-search]');
                const select=get('[data-field=assignee]');
                const results=await api('team_board',{...current,assignee_search:search.value.trim()});
                const selected=select.selectedOptions[0];
                select.innerHTML=choices(results.assignees,select.value);
                if (selected.value && !results.assignees.some(person=>+person.id===+selected.value)) {
                    select.append(selected);
                    select.value=selected.value;
                }
                get('[data-team-search-status]').textContent=status(results);
            });
            const search=get('[data-field=assignee-search]');
            if (search) search.onkeydown=event=>{
                if (event.key==='Enter' && !event.isComposing) {
                    event.preventDefault();
                    get('[data-act=team-find]').click();
                }
            };
            bind('team-add',async ()=>{
                await api('team_post',{...current,body:get('[data-field=body]').value,assignee:+get('[data-field=assignee]').value,
                    anchor:get('[data-field=anchor]')?.checked?String(state.index):''});
                await board();
            });
            bind('team-toggle',async id=>{
                const n=data.notes.find(n=>+n.note_id===+id);
                await api('team_close',{...current,note_id:+id,close:!n.closed_by});await board();
            });
            bind('team-sync',async ()=>{
                const merge=dirty();
                const result=merge?await api('team_merge',{...current,document:doc}):await api('load',{id:doc.id});
                dialog.close();
                edit(result.document,result.history,merge?'':null);
                if (merge) tell($t('Merged locally. Review and save as a new revision.'));
            });
        }
        return board;
    };
});
