@php require_frontend_packages(['fabric']); @endphp

@extends('layout.default')

@section('title', $__t('Design a label'))
@section('viewJsName', 'labeltemplateeditor')

@section('content')
@php
$mayEdit = \Victual\Controllers\Users\User::HasPermissions('LABEL_TEMPLATES_UPDATE');
$mayUpload = \Victual\Controllers\Users\User::HasPermissions('LABEL_ASSETS_CREATE');
$mayPreview = $mayEdit && \Victual\Controllers\Users\User::HasPermissions('LABEL_RENDER_REQUESTS_READ');
$mayPreviewLive = $mayPreview && \Victual\Controllers\Users\User::HasPermissions(\Victual\Services\Labels\FieldCatalogue::DomainPermission($template['entity_kind']))
	&& ($template['entity_kind'] !== 'stock_entry' || \Victual\Controllers\Users\User::HasPermissions('PRODUCTS_READ'));
@endphp
<script>
	Victual.LabelTemplate = {
		Id: {{ $template['id'] }},
		EntityKind: '{{ $template['entity_kind'] }}',
		Name: {!! json_encode($template['name']) !!},
		Assets: {!! json_encode($assets) !!},
		Printers: {!! json_encode($printers) !!},
		Versions: {!! json_encode($versions) !!},
		DefaultVersionId: {!! json_encode($template['default_version_id'] === null ? null : (int)$template['default_version_id']) !!}
	};
</script>

<div class="row">
	<div class="col">
		<h1>{{ $__t('Design a label') }} &mdash; {{ $template['name'] }}</h1>
	</div>
</div>

<div class="row">
	<div class="col-12 col-lg-4">
		<div class="form-group">
			<label for="element-kind">{{ $__t('Add an element') }}</label>
			<div class="input-group">
				<select class="form-control" id="element-kind">
					<option value="text">{{ $__t('Text') }}</option>
					<option value="qr">{{ $__t('QR code') }}</option>
					<option value="rect">{{ $__t('Rectangle') }}</option>
					<option value="line">{{ $__t('Line') }}</option>
					<option value="image">{{ $__t('Image') }}</option>
				</select>
				<div class="input-group-append">
					<button class="btn btn-outline-secondary" id="add-element-button" @if(!$mayEdit) hidden @endif>
						<i class="fa-solid fa-plus"></i>
					</button>
				</div>
			</div>
		</div>

		{{-- The properties of whatever is selected. Rendered from the document rather than
		from the canvas: the document is the thing being edited, and the canvas is a view of
		it. --}}
		<div id="element-properties"></div>

		<hr>

		<div class="form-group">
			<label for="canvas-width-mm">{{ $__t('Label width (mm)') }}</label>
			<input type="number" step="0.01" min="1" class="form-control" id="canvas-width-mm">
			<small class="form-text text-muted">
				{{ $__t('Width runs across the roll, under the print head, and is the width the printer can print, not the width of the tape: 62 mm DK-22251 black and red tape on a QL-820NWB prints 58.42 mm. Length runs along the tape to the cut. A 32 mm cut on that roll is width 58.42 and length 32, and the canvas then shows the long edge on top.') }}
			</small>
		</div>
		<div class="form-group">
			<label for="canvas-orientation">{{ $__t('Reading orientation') }}</label>
			<select class="form-control" id="canvas-orientation">
				<option value="0">{{ $__t('Upright: the roll width is the top edge') }}</option>
				<option value="90">{{ $__t('Turned 90° clockwise: the tape length is the top edge') }}</option>
				<option value="180">{{ $__t('Upside down') }}</option>
				<option value="270">{{ $__t('Turned 90° counter-clockwise: the tape length is the top edge') }}</option>
			</select>
			<small class="form-text text-muted">
				{{ $__t('How the label is read once it is stuck on. Width and length above stay the roll and the tape; turning only changes which edge is the top of the design.') }}
			</small>
		</div>
		<div class="form-group">
			<label for="canvas-height-mm">{{ $__t('Label length (mm), empty for automatic') }}</label>
			<input type="number" step="0.1" min="1" class="form-control" id="canvas-height-mm">
		</div>
		<div class="form-group">
			<label for="canvas-max-height-mm">{{ $__t('Maximum length (mm)') }}</label>
			<input type="number" step="0.1" min="1" class="form-control" id="canvas-max-height-mm">
			<small class="form-text text-muted">
				{{ $__t('Automatic length is bounded: continuous tape is not an unbounded canvas, so a design that grows past this is refused rather than cropped.') }}
			</small>
		</div>

		<hr>

		<button class="btn btn-secondary" id="save-draft-button" @if(!$mayEdit) hidden @endif>
			<i class="fa-solid fa-floppy-disk"></i>&nbsp;{{ $__t('Save draft') }}
		</button>
		<button class="btn btn-success" id="publish-button" @if(!$mayEdit) hidden @endif>
			<i class="fa-solid fa-upload"></i>&nbsp;{{ $__t('Publish a version') }}
		</button>
		<div class="form-check mt-2">
			<input class="form-check-input" type="checkbox" id="publish-make-default" checked>
			<label class="form-check-label" for="publish-make-default">{{ $__t('Print with the version I publish') }}</label>
		</div>

		{{-- Which version prints. A plain print and a live preview use the template's default
		version, and on 2026-10-23 two versions were published while the default stayed on the
		first, so this is stated rather than left to the template list. --}}
		<div class="form-group mt-3">
			<label for="default-version">{{ $__t('Version that prints') }}</label>
			<div class="input-group">
				<select class="form-control" id="default-version">
					{{-- Not `$version`: Blade's @foreach leaves its variable set after the loop, and the
						layout echoes $version (the application version) into every asset URL. --}}
					@foreach($versions as $templateVersion)
					<option value="{{ $templateVersion['id'] }}" @if($templateVersion['id'] === (int)$template['default_version_id']) selected @endif>{{ $__t('Version %s', $templateVersion['version']) }}</option>
					@endforeach
				</select>
				<div class="input-group-append">
					<button class="btn btn-outline-secondary" id="default-version-button" @if(!$mayEdit) hidden @endif @if(count($versions) === 0) disabled @endif>
						{{ $__t('Print with this version') }}
					</button>
				</div>
			</div>
			<small class="form-text" id="default-version-status"></small>
		</div>

		<hr>

		{{-- Fonts and images. A template pins the font it prints with, so there is nowhere
		else for this to live: without an uploaded font there is no text element to add, and
		telling somebody that in the element panel while giving them no way to fix it would be
		a dead end. --}}
		<h5>{{ $__t('Fonts and images') }}</h5>
		<ul class="list-unstyled small" id="asset-list">
			@foreach($assets as $asset)
			<li>
				<i class="fa-solid @if($asset['asset_kind'] == 'font') fa-font @else fa-image @endif"></i>
				{{ $asset['name'] }}
				@if($asset['font_family']) <span class="text-muted">({{ $asset['font_family'] }})</span> @endif
			</li>
			@endforeach
		</ul>
		{{-- Bundled fonts, so a fresh installation can add text without finding and
		uploading a font first. Stored as ordinary assets with their licence (issue #1033). --}}
		<div class="form-group">
			<button class="btn btn-outline-secondary btn-sm" id="starter-fonts-button" @if(!$mayUpload) hidden @endif>
				<i class="fa-solid fa-font"></i>&nbsp;{{ $__t('Add starter fonts') }}
			</button>
			<small class="form-text text-muted">
				{{ $__t('Noto Sans, Noto Sans Bold and Noto Sans Mono, under the SIL Open Font License 1.1.') }}
			</small>
		</div>
		<div class="form-group">
			<label for="asset-file">{{ $__t('Upload a font (TTF or OTF) or a PNG image') }}</label>
			<input type="file" class="form-control-file" id="asset-file" accept=".ttf,.otf,.png">
		</div>
		<div class="form-group">
			<label for="asset-licence">{{ $__t('Licence it is used under') }}</label>
			<input type="text" class="form-control" id="asset-licence"
				placeholder="{{ $__t('for example, SIL Open Font License 1.1') }}">
			<small class="form-text text-muted">
				{{ $__t('Recorded beside the bytes: a household printing labels with a font is redistributing its output, and what it was allowed to do belongs next to it.') }}
			</small>
		</div>
		<button class="btn btn-secondary" id="upload-asset-button" @if(!$mayUpload) hidden @endif>
			<i class="fa-solid fa-upload"></i>&nbsp;{{ $__t('Upload') }}
		</button>

		<hr>

		<div class="form-group">
			<label for="preview-printer">{{ $__t('Preview against') }}</label>
			<select class="form-control" id="preview-printer">
				@foreach($printers as $printer)
				<option value="{{ $printer['id'] }}" @if($printer['is_default'] == 1) selected @endif>{{ $printer['name'] }}</option>
				@endforeach
			</select>
			<small class="form-text text-muted">
				{{ $__t('A preview is rendered by the same renderer that produces a printed label, against that printer\'s media profile. The canvas beside it is a design aid and not a fidelity claim.') }}
			</small>
		</div>
		<button class="btn btn-info" id="preview-button" @if(!$mayPreview) hidden @endif @if(count($printers) === 0) disabled @endif>
			<i class="fa-solid fa-eye"></i>&nbsp;{{ $__t('Render a preview') }}
		</button>

		{{-- What will print. The canvas draws a field as its key and the preview above uses
		example values, so a real value too long for its box is invisible in both. A live
		preview captures the real values of one record and renders them with a published
		version, the same way a print does. --}}
		<div class="form-group mt-3">
			<label for="preview-target-id">{{ $__t('Preview a real record') }}</label>
			<div class="input-group">
				<input type="number"
					min="1"
					step="1"
					class="form-control"
					id="preview-target-id"
					placeholder="{{ $__t('Record number') }}">
				<div class="input-group-append">
					<button class="btn btn-info" id="live-preview-button" @if(!$mayPreviewLive) hidden @endif @if(count($printers) === 0) disabled @endif>
						<i class="fa-solid fa-eye"></i>&nbsp;{{ $__t('Render it') }}
					</button>
				</div>
			</div>
			<small class="form-text text-muted">
				{{ $__t('Renders the version chosen under Version that prints with the real values of this record, as a print of it would come out. The record number is the number at the end of its edit page address. The draft is not used, so publish an edit before previewing it. A record that has no label yet is shown with example values.') }}
			</small>
		</div>

		<div id="template-message"
			class="mt-3"
			role="status"
			aria-live="polite"></div>
	</div>

	<div class="col-12 col-lg-8">
		{{-- Issue #1034. Grid spacing and snapping are this user's, kept in this browser, and
		not part of the template: two people editing one template keep their own grids. --}}
		<div class="form-inline mb-2">
			<div class="form-check mr-3">
				<input class="form-check-input" type="checkbox" id="snap-to-grid">
				<label class="form-check-label" for="snap-to-grid">{{ $__t('Snap to a grid') }}</label>
			</div>
			<label class="mr-2" for="grid-mm">{{ $__t('Grid (mm)') }}</label>
			<input type="number" step="0.1" min="0.1" class="form-control form-control-sm" id="grid-mm" style="width: 6em">
			<small class="form-text text-muted ml-3">
				{{ $__t('Kept in this browser for you, not saved with the template.') }}
			</small>
		</div>
		<div class="border d-inline-block">
			<canvas id="label-canvas"></canvas>
		</div>
		<small class="form-text text-muted"
			id="canvas-centre-note"></small>
		<small class="form-text text-warning"
			id="canvas-margin-note"
			role="status"
			aria-live="polite"></small>
		<small class="form-text text-muted" id="canvas-sample-note">
			{{ $__t('A field is drawn here as its key. The explanation under Field says what a printed label shows in its place.') }}
		</small>

		<div class="mt-3">
			<h5>{{ $__t('Authoritative preview') }}</h5>
			<small class="form-text text-muted mb-2" id="preview-sample-note">
				{{ $__t('The preview is built from example values, not from any real item, and cannot be printed.') }}
			</small>
			<div id="preview-holder"
				class="border d-inline-block p-2">
				<span class="text-muted">{{ $__t('Not rendered yet') }}</span>
			</div>
		</div>
	</div>
</div>
@stop
