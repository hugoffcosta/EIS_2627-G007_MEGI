// Internal conversations: MySQL is the source of truth on both dashboards.
(function(){
    const root=document.getElementById('messages')||document.getElementById('view-messages')||document.getElementById('courier-messages');if(!root)return;
    const list=document.getElementById('chat-list'),area=document.getElementById('chat-messages-body'),input=document.getElementById('chat-input'),form=input.closest('form'),send=form.querySelector('button[type="submit"]')||form.querySelector('button');
    const feedback=document.createElement('p');feedback.className='profile-feedback';feedback.setAttribute('role','status');form.after(feedback);
    let contacts=[],me=0,selected=0,last=0,version=0,loading=false,sending=false,filter='',contactsBusy=false,pending=0;
    const earlier=document.createElement('button');earlier.type='button';earlier.className=root.id==='messages'?'btn-action edit':'btn btn-view';earlier.textContent='Load earlier messages';earlier.hidden=true;root.querySelector('.chat-header').append(earlier);
    const messages=new Map(),drafts=new Map();
    const visible=()=>!document.hidden&&(root.id==='courier-messages'?!root.hidden:root.classList.contains('active'));
    const node=(tag,text,className)=>{const item=document.createElement(tag);if(text!==undefined)item.textContent=text;if(className)item.className=className;return item;};
    const time=value=>value?new Intl.DateTimeFormat('en-GB',{dateStyle:'short',timeStyle:'short'}).format(new Date(String(value).replace(' ','T'))):'';
    const role=person=>person.role==='admin'?'Administrator':person.role==='courier'?(person.company_id?'Affiliate Courier':'Independent Courier'):person.job_title||'Staff';
    async function request(url,options){const response=await fetch(url,options),data=await response.json();if(!response.ok||!data.ok)throw Error(data.error||'Could not load messages.');return data;}
    function renderContacts(){
        list.replaceChildren();let unread=0;
        for(const person of contacts){unread+=Number(person.unread_count)||0;if(![person.name,role(person)].join(' ').toLowerCase().includes(filter))continue;
            const item=node('li',undefined,'chat-item'+(Number(person.user_id)===selected?' active':'')+(Number(person.unread_count)>0?' unread':''));item.tabIndex=0;
            const avatar=node('span',person.name.split(/\s+/).filter(Boolean).map(part=>part[0]).slice(0,2).join(''),'chat-avatar'),info=node('div',undefined,'chat-info'),heading=node('div',undefined,'chat-name-row');heading.append(node('strong',person.name),node('small',Number(person.unread_count)>0?String(person.unread_count):''));info.append(heading,node('p',person.last_message||role(person),'chat-preview'));item.append(avatar,info);
            if(person.photo_url){const initials=avatar.textContent,image=node('img');image.alt=person.name;image.loading='lazy';image.addEventListener('error',()=>{avatar.textContent=initials;});image.src=person.photo_url;avatar.replaceChildren(image);}
            item.addEventListener('click',()=>select(Number(person.user_id)));item.addEventListener('keydown',event=>{if(event.key==='Enter'||event.key===' '){event.preventDefault();item.click();}});list.append(item);
        }
        const badge=document.getElementById('unread-msg-count');if(badge){badge.textContent=String(unread);badge.hidden=unread===0;}
        if(!list.children.length)list.append(node('li','No contacts found.','chat-item'));
        const person=contacts.find(p=>Number(p.user_id)===selected);if(person){document.getElementById('chat-active-name').textContent=person.name;document.getElementById('chat-active-role').textContent=role(person);}
    }
    function renderMessages(){
        const bottom=area.scrollHeight-area.scrollTop-area.clientHeight<80;area.replaceChildren();
        if(!messages.size){const empty=node('div',undefined,'empty-state');empty.append(node('p',selected?'There are no messages yet. Write below to start the conversation.':'Choose a contact to start a conversation.'));area.append(empty);}
        for(const message of [...messages.values()].sort((a,b)=>a.message_id-b.message_id)){
            const bubble=node('div',undefined,'message '+(Number(message.sender_user_id)===me?'outgoing':'incoming')),text=node('p',message.body);text.style.whiteSpace='pre-wrap';bubble.append(text,node('span',time(message.created_at),'msg-time'));area.append(bubble);
        }
        input.disabled=!selected;send.disabled=!selected||sending;if(bottom||last===0)area.scrollTop=area.scrollHeight;
    }
    async function loadMessages(){
        if(!selected||!visible()||loading)return;loading=true;const peer=selected,token=version,initial=last===0;
        try{const data=await request('backend/api/messages.php?action=conversation&user_id='+peer+'&after_id='+last,{cache:'no-store'});if(peer!==selected||token!==version)return;me=Number(data.user_id);if(initial)earlier.hidden=!data.has_earlier;for(const message of data.messages){messages.set(Number(message.message_id),message);last=Math.max(last,Number(message.message_id));}if(data.messages.length||!messages.size)renderMessages();feedback.textContent='';}
        catch(error){if(token===version)feedback.textContent=error.message;}finally{loading=false;if(peer!==selected)loadMessages();}
    }
    async function refreshContacts(){
        if(contactsBusy||document.hidden)return;contactsBusy=true;
        try{const data=await request('backend/api/messages.php',{cache:'no-store'});contacts=data.contacts;me=Number(data.user_id);if(selected&&!contacts.some(p=>Number(p.user_id)===selected)){selected=0;last=0;messages.clear();}renderContacts();if(pending&&contacts.some(p=>Number(p.user_id)===pending))await select(pending);else if(!selected&&contacts.length)await select(Number(contacts[0].user_id));}
        catch(error){feedback.textContent=error.message;}finally{contactsBusy=false;}
    }
    async function select(id){
        pending=id;if(!contacts.some(person=>Number(person.user_id)===id)){await refreshContacts();if(!contacts.some(person=>Number(person.user_id)===id))return;}
        pending=0;
        if(selected!==id){earlier.hidden=true;if(selected)drafts.set(selected,input.value);selected=id;version++;last=0;messages.clear();input.value=drafts.get(id)||'';renderMessages();}
        renderContacts();await loadMessages();
    }
    async function submit(event){
        event.preventDefault();const body=input.value.trim(),peer=selected;if(!body||!peer||sending)return;
        if(body.length>5000){feedback.textContent='Messages must contain at most 5000 characters.';return;}sending=true;send.disabled=true;feedback.textContent='Sending...';
        try{await request('backend/api/messages.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({recipient_user_id:peer,body})});drafts.delete(peer);if(selected===peer&&input.value.trim()===body)input.value='';await loadMessages();await refreshContacts();feedback.textContent='';}
        catch(error){feedback.textContent=error.message;}finally{sending=false;send.disabled=!selected;}
    }
    earlier.addEventListener('click',async()=>{
        if(!selected||!messages.size)return;const peer=selected,token=version,first=Math.min(...messages.keys()),height=area.scrollHeight;earlier.disabled=true;
        try{const data=await request('backend/api/messages.php?action=conversation&user_id='+peer+'&before_id='+first,{cache:'no-store'});if(peer!==selected||token!==version)return;for(const message of data.messages)messages.set(Number(message.message_id),message);earlier.hidden=!data.has_earlier;renderMessages();area.scrollTop=area.scrollHeight-height;}
        catch(error){feedback.textContent=error.message;}finally{earlier.disabled=false;}
    });
    window.internalMessaging={select,refresh:async()=>{await refreshContacts();await loadMessages();},send:submit,filter:value=>{filter=String(value).toLowerCase();renderContacts();}};
    window.sendMessage=submit;window.filterChats=window.internalMessaging.filter;
    window.addEventListener('hashchange',()=>{if(root.id==='courier-messages')setTimeout(()=>{if(visible())window.internalMessaging.refresh();},0);});
    input.maxLength=5000;renderMessages();refreshContacts();
    setInterval(()=>{if(!document.hidden){refreshContacts();loadMessages();}},4000);
})();
