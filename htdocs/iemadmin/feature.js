const story = document.getElementById('story');
const facebookText = document.getElementById('facebook_text');
const override = document.getElementById('facebook_text_override');
const regenerate = document.getElementById('facebook_text_regenerate');
const status = document.getElementById('facebook_text_status');
const at = document.getElementById('at');
const atOn = document.getElementById('at_on');
let timer;
let requestId = 0;

facebookText.disabled = false;
regenerate.disabled = false;

async function updatePreview(replaceEdited = false) {
    const currentRequest = ++requestId;
    status.textContent = 'Updating preview...';
    const data = new URLSearchParams({
        facebook_preview: 'yes',
        preview_story: story.value,
        preview_at: atOn.checked ? at.value : '',
    });
    try {
        const response = await fetch('feature.php', {method: 'POST', body: data});
        if (!response.ok) {
            throw new Error(`Preview request failed (HTTP ${response.status}).`);
        }
        const result = await response.json();
        if (typeof result.text !== 'string') {
            throw new Error('Invalid preview response.');
        }
        if (currentRequest === requestId && (replaceEdited || override.value !== 'yes')) {
            facebookText.value = result.text;
            override.value = 'no';
            status.textContent = 'Preview follows the story. Edit it to customize the Facebook post.';
        }
    } catch (error) {
        if (currentRequest === requestId) {
            status.textContent = override.value === 'yes'
                ? `${error.message} Your edited text is unchanged.`
                : `${error.message} Text will be generated when publishing unless edited.`;
        }
    }
}

function storyChanged() {
    clearTimeout(timer);
    requestId++;
    if (override.value === 'yes') {
        status.textContent = 'Preview was edited and will not update automatically. Regenerate to use the current story.';
        return;
    }
    status.textContent = 'Updating preview...';
    timer = setTimeout(updatePreview, 300);
}

story.addEventListener('input', storyChanged);
at.addEventListener('input', storyChanged);
atOn.addEventListener('change', storyChanged);
facebookText.addEventListener('input', () => {
    clearTimeout(timer);
    requestId++;
    override.value = 'yes';
    status.textContent = 'Using your edited Facebook text. Regenerate to follow the story again.';
});
regenerate.addEventListener('click', () => {
    clearTimeout(timer);
    updatePreview(true);
});
updatePreview();
