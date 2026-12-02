<script>
    /**
     * One conversation in a small window at the foot of the page: its people and whether they are
     * here, the conversation itself, and in its header the whole page (↗), its own ⋮ menu,
     * minimise and close. Minimised, it is its header, with what is unread.
     */
    import Avatar from './Avatar.svelte';
    import { assistant, isAnalyst } from './extras.js';
    import Conversation from './Conversation.svelte';
    import { t } from './t.js';
    import { dismiss } from './dismiss.js';
    import { withFormer, sign, minutesUntilTomorrow, pageLink } from './logic.js';

    let { api, conversation, me, props, customEmoji = {}, focused = false, online = {}, avatars = {}, minimised = false, onminimise, onclose, onread, onchange, onerror } = $props();

    const other = $derived((conversation.members || []).find((id) => id !== me) ?? me);
    const title = $derived(conversation.title || (conversation.slug ? '#' + conversation.slug : ''));
    const leavable = $derived(conversation.kind !== 'dm' && conversation.kind !== 'bot');
    const whole = $derived(pageLink(props.page, props.popout, '#/c/' + conversation.id));

    let menuOpen = $state(false);
    let renaming = $state(false);
    let confirmingLeave = $state(false);
    let newName = $state('');

    /** Close the menu, back to its own first screen, for the next time it opens. */
    function closeMenu() {
        menuOpen = false;
        renaming = false;
        confirmingLeave = false;
    }

    /** The ⋮ button itself: opens at its first screen, or closes back to it. */
    function toggleMenu() {
        if (menuOpen) {
            closeMenu();
        } else {
            menuOpen = true;
        }
    }

    /** Mute `minutes` (FW-610's `duration`), or for good where `minutes` is 0. */
    async function mute(minutes) {
        closeMenu();
        try {
            await api.post('notify/' + conversation.id, minutes > 0 ? { duration: minutes } : { muted: true });
            onchange?.();
        } catch (err) {
            onerror?.(err.message);
        }
    }

    async function unmute() {
        closeMenu();
        try {
            await api.post('notify/' + conversation.id, { muted: false });
            onchange?.();
        } catch (err) {
            onerror?.(err.message);
        }
    }

    async function markRead() {
        closeMenu();
        try {
            await api.post('read/' + conversation.id, { message: conversation.lastMessageId || 0 });
            onread?.(conversation.id);
        } catch (err) {
            onerror?.(err.message);
        }
    }

    async function toggleStar() {
        closeMenu();
        try {
            await api.post('star/' + conversation.id, { on: !conversation.starred });
            onchange?.();
        } catch (err) {
            onerror?.(err.message);
        }
    }

    function startRename() {
        newName = conversation.name || title;
        renaming = true;
    }

    async function submitRename() {
        try {
            await api.post('rename/' + conversation.id, { name: newName });
            closeMenu();
            onchange?.();
        } catch (err) {
            onerror?.(err.message);
        }
    }

    async function doLeave() {
        try {
            await api.post('leave/' + conversation.id, {});
            closeMenu();
            onclose?.();
            onchange?.();
        } catch (err) {
            onerror?.(err.message);
        }
    }
</script>

<section class="pf-conv-window" class:pf-conv-window-min={minimised} aria-label={title}>
    <header class="pf-conv-window-head">
        <button type="button" class="pf-conv-window-title" onclick={onminimise} aria-expanded={!minimised}>
            {#if withFormer(conversation, me)}
                <Avatar name={title} former small />
            {:else if conversation.kind === 'dm' && other !== null}
                <Avatar id={other} name={title} online={!!online[other]} src={conversation.avatar || avatars[other]} html={isAnalyst(conversation) ? assistant().html : null} small />
            {:else if conversation.kind === 'bot'}
                <span class="pf-conv-avatar pf-conv-avatar-sm pf-conv-avatar-system" aria-hidden="true">⚙</span>
            {:else}
                <span class="pf-conv-avatar pf-conv-avatar-sm pf-conv-avatar-group" aria-hidden="true">{#if sign(conversation).image}<img class="pf-conv-avatar-img" src={sign(conversation).image} alt="" loading="lazy" />{:else}{sign(conversation).text}{/if}</span>
            {/if}
            <span class="pf-conv-window-name">{title}</span>
            {#if minimised && conversation.unread > 0}<span class="pf-conv-badge">{conversation.unread}</span>{/if}
        </button>
        <a class="pf-conv-window-btn" href={whole.href} target={whole.target} title={t('Open the whole page')} aria-label={t('Open the whole page')}>↗</a>
        <button type="button" class="pf-conv-window-btn" data-pf-toggle title={t('More')} aria-label={t('More')} aria-expanded={menuOpen} onclick={toggleMenu}>⋮</button>
        <button type="button" class="pf-conv-window-btn" title={minimised ? t('Open') : t('Minimise')} aria-label={minimised ? t('Open') : t('Minimise')} onclick={onminimise}>{minimised ? '▴' : '–'}</button>
        <button type="button" class="pf-conv-window-btn" title={t('Close')} aria-label={t('Close')} onclick={onclose}>✕</button>
    </header>
    {#if menuOpen}
        <div class="pf-conv-menu" role="menu" aria-label={t('More')} use:dismiss={closeMenu}>
            {#if confirmingLeave}
                <span>{t('Leave this conversation? Its members can add you back.')}</span>
                <button type="button" class="pf-conv-btn pf-conv-danger" onclick={doLeave}>{t('Leave')}</button>
                <button type="button" class="pf-conv-btn" onclick={() => (confirmingLeave = false)}>{t('Cancel')}</button>
            {:else if renaming}
                <input class="pf-conv-input" bind:value={newName} maxlength="80" aria-label={t('Conversation name')}
                    onkeydown={(e) => { if (e.key === 'Enter') { submitRename(); } else if (e.key === 'Escape') { renaming = false; } }} />
                <button type="button" class="pf-conv-btn pf-conv-btn-primary" onclick={submitRename}>{t('Save')}</button>
                <button type="button" class="pf-conv-btn" onclick={() => (renaming = false)}>{t('Cancel')}</button>
            {:else}
                {#if conversation.muted}
                    <button type="button" role="menuitem" onclick={unmute}>{t('Unmute')}</button>
                {:else}
                    <button type="button" role="menuitem" onclick={() => mute(60)}>{t('Mute for an hour')}</button>
                    <button type="button" role="menuitem" onclick={() => mute(480)}>{t('Mute for 8 hours')}</button>
                    <button type="button" role="menuitem" onclick={() => mute(minutesUntilTomorrow())}>{t('Mute until tomorrow')}</button>
                    <button type="button" role="menuitem" onclick={() => mute(0)}>{t('Mute')}</button>
                {/if}
                {#if conversation.unread > 0}
                    <button type="button" role="menuitem" onclick={markRead}>{t('Mark as read')}</button>
                {/if}
                <button type="button" role="menuitem" onclick={toggleStar}>{conversation.starred ? t('Unstar') : t('Star')}</button>
                {#if leavable}
                    <button type="button" role="menuitem" onclick={startRename}>{t('Rename')}</button>
                    <button type="button" role="menuitem" class="pf-conv-danger" onclick={() => (confirmingLeave = true)}>{t('Leave')}</button>
                {/if}
            {/if}
        </div>
    {/if}
    {#if !minimised}
        <div class="pf-conv-window-body">
            <Conversation {api} id={conversation.id} {me} emoji={props.emoji} {customEmoji} maxFileMb={props.maxFileMb} maxVideoMb={props.maxVideoMb} {online} compact
                autofocus={focused} onread={onread} {onerror} />
        </div>
    {/if}
</section>
