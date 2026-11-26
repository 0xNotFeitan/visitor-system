
document.addEventListener('DOMContentLoaded', function () {

    // Main form elements.
    const destination = document.getElementById('destination');
    const banner = document.getElementById('adminStatusBanner');
    const icon = document.getElementById('statusIcon');
    const title = document.getElementById('statusTitle');
    const messagePreview = document.getElementById('statusMessagePreview');

    const visitorDetails = document.getElementById('visitorDetails');
    const messageMode = document.getElementById('messageMode');

    const submissionMode = document.getElementById('submission_mode');
    const availabilitySnapshot = document.getElementById('availability_snapshot');
    const statusMessageSnapshot = document.getElementById('status_message_snapshot');
    const adminId = document.getElementById('admin_id');

    const detailsTitle = document.getElementById('detailsTitle');
    const submitButton = document.getElementById('submitButton');
    const checkinForm = document.getElementById('checkinForm');
    const submissionAnnouncement = document.getElementById('submissionAnnouncement');

    // Separate field sections.
    const normalFields = document.getElementById('normalFields');
    const alternateFields = document.getElementById('alternateFields');

    // Faculty autocomplete elements.
    const faculty = document.getElementById('faculty');
    const suggestions = document.getElementById('facultySuggestions');

    // Recognized office availability statuses.
    const statusConfig = {
        available: {
            icon: '✓',
            title: 'Available',
            className: 'status-available'
        },

        busy: {
            icon: '⏱',
            title: 'Busy',
            className: 'status-busy'
        },

        away: {
            icon: '☾',
            title: 'Away',
            className: 'status-away'
        },

        unavailable: {
            icon: '✕',
            title: 'Unavailable',
            className: 'status-unavailable'
        }
    };


    // Show or hide a group of fields and enable or disable its inputs.
    function setFieldSection(section, visible) {

        if (!section) {
            return;
        }

        section.style.display = visible ? 'block' : 'none';

        section.querySelectorAll('input, textarea, select').forEach(function (field) {

            field.disabled = !visible;

            if (field.hasAttribute('data-normal-required') ||
                field.hasAttribute('data-message-required')) {

                field.required = visible;

            }

        });

    }


    // Display an availability error and prevent visitor submission.
    function showAvailabilityError(text) {

        banner.className = 'status-banner status-unavailable';
        banner.style.display = 'flex';

        icon.textContent = '!';
        icon.className = 'status-icon';

        title.textContent = 'Availability could not be verified';
        messagePreview.textContent = text;

        visitorDetails.style.display = 'none';
        messageMode.style.display = 'none';

        setFieldSection(normalFields, false);
        setFieldSection(alternateFields, false);

        submissionMode.value = '';

        availabilitySnapshot.value = '';
        statusMessageSnapshot.value = '';
        adminId.value = '';

        submitButton.disabled = true;

    }


    // Switch the form between normal check-in and alternate message.
    function applyAvailability(data) {

        const status = data.status;

        // Fail closed if the server returns an unexpected status.
        if (!Object.prototype.hasOwnProperty.call(statusConfig, status)) {

            showAvailabilityError(
                'The office returned an invalid availability status. Please try again.'
            );

            return;

        }

        const config = statusConfig[status];
        const isAvailable = status === 'available';

        banner.className = 'status-banner ' + config.className;
        banner.style.display = 'flex';

        icon.textContent = config.icon;
        icon.className = 'status-icon';

        title.textContent = 'This office is currently ' + config.title;

        messagePreview.textContent =
            data.message ||
            (
                isAvailable
                    ? 'You can proceed with normal check-in.'
                    : 'You can leave a message for this office.'
            );

        // Keep the availability snapshot for compatibility.
        // The server must independently verify the real status.
        availabilitySnapshot.value = status;
        statusMessageSnapshot.value = data.message || '';

        // This hidden value is informational only.
        // The server must not trust it for authorization.
        adminId.value = data.source_user?.id || '';

        // Display the visitor form.
        visitorDetails.style.display = 'block';

        // Common fields are always enabled and required.
        visitorDetails.querySelectorAll('[data-common-required]').forEach(function (field) {

            field.disabled = false;
            field.required = true;

        });

        if (isAvailable) {

            // Normal check-in.
            setFieldSection(normalFields, true);
            setFieldSection(alternateFields, false);

            messageMode.style.display = 'none';

            detailsTitle.textContent = 'VISITOR DETAILS';

            submissionMode.value = 'normal';

            submitButton.textContent = 'Check In';
            submitButton.value = 'normal';

        } else {

            // Alternate message.
            setFieldSection(normalFields, false);
            setFieldSection(alternateFields, true);

            messageMode.style.display = 'block';

            detailsTitle.textContent = 'LEAVE A MESSAGE';

            submissionMode.value = 'alternate';

            submitButton.textContent = 'Send Message';
            submitButton.value = 'alternate';

        }

        submitButton.disabled = false;

    }

// Track availability requests to prevent outdated responses
// from changing the currently selected destination's status.
    let availabilityRequestId = 0;
    // Load the selected destination's availability.
   async function loadAvailability() {
    const currentRequestId = ++availabilityRequestId;
    const requestedDestinationId = destination.value;
        // Reset the form when no destination is selected.
        if (!destination.value) {

            banner.style.display = 'none';
            visitorDetails.style.display = 'none';
            messageMode.style.display = 'none';

            setFieldSection(normalFields, false);
            setFieldSection(alternateFields, false);

            submissionMode.value = '';

            availabilitySnapshot.value = '';
            statusMessageSnapshot.value = '';
            adminId.value = '';

            submitButton.disabled = false;
            submitButton.textContent = 'Continue';
            submitButton.value = 'normal';

            return;

        }

        // Prevent submission while availability is being checked.
        banner.className = 'status-banner status-loading';
        banner.style.display = 'flex';

        icon.textContent = '⟳';
        icon.className = 'status-icon';

        title.textContent = 'Checking availability...';
        messagePreview.textContent = 'Please wait.';

        visitorDetails.style.display = 'none';
        messageMode.style.display = 'none';

        setFieldSection(normalFields, false);
        setFieldSection(alternateFields, false);

        submissionMode.value = '';

        availabilitySnapshot.value = '';
        statusMessageSnapshot.value = '';
        adminId.value = '';

        submitButton.disabled = true;

        try {

            const response = await fetch(
    'get_destination_availability.php?destination_id=' +
    encodeURIComponent(requestedDestinationId),
    {
        cache: 'no-store'
    }
);

            const data = await response.json();

            if (!response.ok || !data.ok) {
                throw new Error('Availability request failed.');
            }

         // Ignore outdated responses.
if (
    currentRequestId !== availabilityRequestId ||
    destination.value !== requestedDestinationId
) {
    return;
}

            applyAvailability(data);

} catch (error) {

    // Ignore errors from outdated requests.
    if (
        currentRequestId !== availabilityRequestId ||
        destination.value !== requestedDestinationId
    ) {
        return;
    }

    showAvailabilityError(
        'Please try selecting the destination again. If the problem continues, contact reception.'
    );

}

    }


    // Check availability whenever the visitor changes destination.
    destination.addEventListener('change', loadAvailability);


    // Faculty autocomplete suggestions.
    const facultyList = [
        'Faculty of Engineering',
        'Faculty of Veterinary Medicine',
        'Faculty of The Social Sciences',
        'Faculty of Technology',
        'Faculty of Renewable Natural Resources',
        'Faculty of Public Health',
        'Faculty of Pharmacy',
        'Faculty of Nursing',
        'Faculty of Multidisciplinary Studies',
        'Faculty of Law',
        'Faculty of Environmental Design and Management',
        'Faculty of Education',
        'Faculty of Economics and Management Sciences',
        'Faculty of Dentistry',
        'Faculty of Computing',
        'Faculty of Clinical Sciences',
        'Faculty of Basic Medical Sciences',
        'Faculty of Basic Clinical Sciences',
        'Faculty of Arts',
        'Faculty of Agriculture'
    ];


if (faculty && suggestions) {

    let activeSuggestionIndex = -1;
  faculty.addEventListener('input', function () {

    const search = faculty.value.toLowerCase().trim();

    activeSuggestionIndex = -1;
    faculty.setAttribute('aria-activedescendant', '');
    suggestions.innerHTML = '';

    if (!search) {
        suggestions.style.display = 'none';
        faculty.setAttribute('aria-expanded', 'false');
        return;
    }

    const matches = facultyList.filter(function (item) {
        return item.toLowerCase().includes(search);
    });


    matches.forEach(function (item, index) {

        const suggestion = document.createElement('div');

        suggestion.className = 'suggestion-item';
        suggestion.textContent = item;
        suggestion.id = 'facultySuggestion-' + index;
        suggestion.setAttribute('role', 'option');
        suggestion.setAttribute('aria-selected', 'false');

        suggestion.addEventListener('click', function () {
            faculty.value = item;
            suggestions.style.display = 'none';
            faculty.setAttribute('aria-expanded', 'false');
            faculty.setAttribute('aria-activedescendant', '');
            activeSuggestionIndex = -1;
        });

        suggestions.appendChild(suggestion);

    });

    const hasSuggestions = suggestions.children.length > 0;

    suggestions.style.display = hasSuggestions ? 'block' : 'none';
    faculty.setAttribute('aria-expanded', hasSuggestions ? 'true' : 'false');

});
    faculty.addEventListener('keydown', function (event) {

const options = suggestions.querySelectorAll('.suggestion-item');

if (event.key === 'Escape') {

    suggestions.style.display = 'none';

    faculty.setAttribute('aria-expanded', 'false');
    faculty.setAttribute('aria-activedescendant', '');

    activeSuggestionIndex = -1;

    return;
}

if (!options.length) {
    return;
}

        if (event.key === 'ArrowDown') {

            event.preventDefault();

            activeSuggestionIndex =
                (activeSuggestionIndex + 1) % options.length;

        } else if (event.key === 'ArrowUp') {

            event.preventDefault();

            activeSuggestionIndex =
                activeSuggestionIndex <= 0
                    ? options.length - 1
                    : activeSuggestionIndex - 1;

        } else if (event.key === 'Enter' && activeSuggestionIndex >= 0) {

            event.preventDefault();
            options[activeSuggestionIndex].click();

            return;



        } else {
            return;
        }

        options.forEach(function (option, index) {

            const isActive = index === activeSuggestionIndex;

            option.setAttribute('aria-selected', isActive ? 'true' : 'false');

        });

        faculty.setAttribute(
            'aria-activedescendant',
            options[activeSuggestionIndex].id
        );

    });

document.addEventListener('click', function (event) {

    if (!event.target.closest('.autocomplete-container')) {

        suggestions.style.display = 'none';

        faculty.setAttribute('aria-expanded', 'false');
        faculty.setAttribute('aria-activedescendant', '');

        activeSuggestionIndex = -1;

    }

});

    }

// Prevent duplicate form submissions and show submission feedback.
if (checkinForm && submitButton) {

    let isSubmitting = false;

    checkinForm.addEventListener('submit', function (event) {

        if (isSubmitting) {
            event.preventDefault();
            return;
        }

        isSubmitting = true;

        submitButton.textContent = 'Submitting...';
        if (submissionAnnouncement) {
    submissionAnnouncement.textContent =
        submissionMode.value === 'alternate'
            ? 'Sending your message. Please wait.'
            : 'Submitting your check-in. Please wait.';
}
        if (submissionAnnouncement) {
    submissionAnnouncement.textContent =
        submissionMode.value === 'alternate'
            ? 'Sending your message. Please wait.'
            : 'Submitting your check-in. Please wait.';
}

    });

} // Closes the submission handler condition.

});
