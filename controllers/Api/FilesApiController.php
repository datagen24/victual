<?php

namespace Victual\Controllers\Api;

use Victual\Controllers\Users\PermissionMissingException;
use Victual\Controllers\Users\User;
use Victual\Controllers\Users\UserfileOwnerPolicy;
use Victual\Services\DatabaseService;
use Victual\Services\FilesService;
use Victual\Services\Storage\FileStorage;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpException;
use Slim\Psr7\Stream;

/**
 * Serves the /api/files endpoints for uploading, serving and deleting files
 * (e.g. product or recipe pictures). The {group} route argument must be one of
 * the FileGroups defined in the OpenAPI spec and the {fileName} route argument
 * is expected to be BASE64 encoded.
 *
 * Each group has separate upload and deletion permissions. Uploads also check
 * the extension and, for images, the content before the file is kept.
 * Serving answers with a type from a fixed list or hands the file over as a
 * download, never with a sniffed type inline. Sweep finding S2.
 *
 * Reading is gated fail-closed by GROUP_READ_PERMISSIONS: a group absent from that
 * table is refused rather than served to whoever asks. Sweep finding S32.
 */
class FilesApiController extends BaseApiController
{
	/**
	 * Extensions that may be stored as an image, and are served inline when their
	 * content really is one.
	 */
	const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

	/**
	 * The media types whose body is read before UploadFile() runs: the parsers Slim's
	 * BodyParsingMiddleware registers, plus multipart/form-data, which PHP reads itself.
	 */
	const CONSUMED_MEDIA_TYPES = ['application/json', 'application/x-www-form-urlencoded', 'application/xml', 'text/xml', 'multipart/form-data'];

	// Replacing a file takes two operations. Neither permission implies the other.
	const GROUP_WRITE_PERMISSIONS = [
		'productpictures' => ['PUT' => User::PERMISSION_PRODUCT_PICTURES_CREATE, 'DELETE' => User::PERMISSION_PRODUCT_PICTURES_DELETE],
		'recipepictures' => ['PUT' => User::PERMISSION_RECIPE_PICTURES_CREATE, 'DELETE' => User::PERMISSION_RECIPE_PICTURES_DELETE],
		'equipmentmanuals' => ['PUT' => User::PERMISSION_EQUIPMENT_MANUALS_CREATE, 'DELETE' => User::PERMISSION_EQUIPMENT_MANUALS_DELETE],
		'userfiles' => ['PUT' => User::PERMISSION_USERFILES_CREATE, 'DELETE' => User::PERMISSION_USERFILES_DELETE],
		'userpictures' => ['PUT' => User::PERMISSION_USER_PICTURES_CREATE, 'DELETE' => User::PERMISSION_USER_PICTURES_DELETE]
	];

	const OWNER_GOVERNED = 'OWNER_GOVERNED';

	/**
	 * All three routes reject groups absent from this map (S32). A userfile needs
	 * authorization from every owning record, even for a thumbnail (ADR-0048).
	 * The caller's own avatar has a separate exception in CheckGroupReadPermission.
	 */
	const GROUP_READ_PERMISSIONS = [
		'productpictures' => User::PERMISSION_PRODUCT_PICTURES_READ,
		'recipepictures' => User::PERMISSION_RECIPE_PICTURES_READ,
		'equipmentmanuals' => User::PERMISSION_EQUIPMENT_MANUALS_READ,
		'userfiles' => self::OWNER_GOVERNED,
		'userpictures' => User::PERMISSION_USER_PICTURES_READ
	];

	/**
	 * What may be stored in each group. An upload of anything else is refused rather
	 * than stored and dealt with at serving time: a file the browser will not be asked
	 * to render is still a file every other user can be handed a link to.
	 */
	const GROUP_ALLOWED_EXTENSIONS = [
		'productpictures' => self::IMAGE_EXTENSIONS,
		'recipepictures' => self::IMAGE_EXTENSIONS,
		'userpictures' => self::IMAGE_EXTENSIONS,
		'equipmentmanuals' => ['pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp'],
		// Userfields of type file take whatever a household attaches to a record. The
		// list is deliberately about document formats, and deliberately without the
		// ones a browser executes in this origin - svg, html, xhtml, xml, js.
		'userfiles' => [
			'pdf', 'txt', 'md', 'csv', 'rtf',
			'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
			'odt', 'ods', 'odp', 'zip',
			'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'tif', 'tiff', 'heic'
		]
	];

	/**
	 * Content types that are served inline. Everything else is a download.
	 *
	 * Deliberately without image/svg+xml, which is a script document. PDF is here
	 * because the equipment manual is shown in an <embed> and a PDF cannot reach the
	 * page that embeds it; it is served with this exact type and X-Content-Type-Options,
	 * so it is never treated as anything else.
	 */
	const INLINE_SERVED_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf'];

	/**
	 * The picture sizes a downscaled variant may be cached at.
	 *
	 * Sweep finding S10: best_fit_height/best_fit_width were only checked with is_numeric,
	 * and every distinct pair decodes the image again and stores another copy, so a caller
	 * could ask for a million of them. Only five sizes are actually asked for - 32 and 64
	 * for the list thumbnails, 250 for a userfield picture, 400 for the detail views - and
	 * 800 is here as a sane larger default for a client that wants something better than a
	 * detail view without inventing its own size.
	 *
	 * A value outside the list snaps to the nearest one rather than being refused, so an
	 * existing client asking for 401 keeps getting a picture. It is a cache key, not a
	 * contract: the response is still an image of about the size that was asked for.
	 */
	const ALLOWED_BEST_FIT_SIZES = [32, 64, 250, 400, 800];

	/** Check the operation before looking up a file or reading an upload body. */
	private function AuthorizedWriteName(Request $request, array $args, string $operation): string
	{
		$group = $args['group'];
		$this->CheckGroupIsKnown($group);
		$permission = self::GROUP_WRITE_PERMISSIONS[$group][$operation];
		$selfEditor = $group === 'userpictures' && User::HasPermissions(User::PERMISSION_USERS_EDIT_SELF);
		if (!$selfEditor)
		{
			User::CheckPermission($request, $permission);
		}

		if ($operation === 'PUT')
		{
			$this->CheckUploadMediaType($request);
		}
		$fileName = $this->CheckFileName($args['fileName']);
		if ($group === 'userpictures')
		{
			$this->CheckUserPictureWrite($request, $fileName, $operation, $selfEditor);
		}

		return $fileName;
	}

	/**
	 * Throws unless $group has a row in GROUP_READ_PERMISSIONS - the fail-closed check
	 * for "is this a real file group" that all three routes below consult in place of
	 * checking the OpenAPI FileGroups enum directly.
	 */
	protected function CheckGroupIsKnown(string $group): void
	{
		if (!array_key_exists($group, self::GROUP_READ_PERMISSIONS))
		{
			throw new EInvalidApiQuery('Invalid file group');
		}
	}

	/**
	 * Throws unless the caller may read a file from the given group. Fail-closed via
	 * CheckGroupIsKnown; a mapped null permission is a decided "open to any
	 * authenticated caller", and OWNER_GOVERNED defers to UserfileOwnerPolicy.
	 *
	 * The nav bar displays the caller's own avatar even without USER_PICTURES_READ.
	 * The same ownership check applies when deleting a personal picture.
	 *
	 * VICTUAL_USER_PICTURE_FILE_NAME is users.picture_file_name for the caller, and
	 * PUT /api/users/{self} lets USERS_EDIT_SELF write that column verbatim with no
	 * check that the caller uploaded the file or that somebody else owns it - so the
	 * name alone is caller-writable and cannot be trusted to mean "my picture" (issue
	 * #177). picture_file_name carries no uniqueness constraint, so the question this
	 * asks is deliberately "does any *other* row claim it", not "does fetch() turn up
	 * a row of mine" - the latter can land on the caller's own duplicate of a name
	 * someone else also claims and grant the read anyway. Same property
	 * CheckUserPictureWrite's owner lookup enforces on delete.
	 *
	 * @throws PermissionMissingException
	 */
	protected function CheckGroupReadPermission(Request $request, string $group, ?string $fileName = null): void
	{
		$this->CheckGroupIsKnown($group);

		// Never for a derivative name: the column is caller-writable, so "<victim>__downscaledto..."
		// would otherwise be a way to a cached or freshly made thumbnail of the victim's picture
		if ($group === 'userpictures' && $fileName !== null
			&& !str_contains($fileName, FilesService::DOWNSCALED_INFIX)
			&& defined('VICTUAL_USER_PICTURE_FILE_NAME') && $fileName === VICTUAL_USER_PICTURE_FILE_NAME)
		{
			$otherOwner = $this->DB->users()->where('picture_file_name = :1 AND id != :2', $fileName, (int)VICTUAL_USER_ID)->fetch();

			if ($otherOwner === null)
			{
				return;
			}
		}

		$permission = self::GROUP_READ_PERMISSIONS[$group];
		if ($permission === self::OWNER_GOVERNED)
		{
			// Decided before the file is looked up and before a derivative is made, from the
			// original's name: a refused caller learns neither that it exists nor who owns it
			UserfileOwnerPolicy::Check($request, (string)$fileName);
		}
		elseif ($permission !== null)
		{
			User::CheckPermission($request, $permission);
		}
	}

	/**
	 * Throws unless the given file name carries an extension the group accepts.
	 */
	protected function CheckFileExtension(string $group, string $fileName): void
	{
		$extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

		if (!in_array($extension, self::GROUP_ALLOWED_EXTENSIONS[$group] ?? []))
		{
			throw new \Exception('File type not allowed for this file group');
		}
	}

	/**
	 * DELETE /api/files/{group}/{fileName} - deletes the given file.
	 * Returns 204 on success or a 400 error response (invalid file group or filename).
	 */
	public function DeleteFile(Request $request, Response $response, array $args)
	{
		return $this->HandleApiCall($response, function () use ($args, $request, $response)
		{
			$fileName = $this->AuthorizedWriteName($request, $args, 'DELETE');

			if ($args['group'] === 'userfiles')
			{
				// A referenced file needs every owner's read permission, or deleting it and
				// uploading new bytes under the same name replaces a protected file (#920)
				DatabaseService::GetInstance()->InTransaction(function () use ($request, $args, $fileName)
				{
					UserfileOwnerPolicy::LockOwnership();
					UserfileOwnerPolicy::CheckByteMutation($request, $fileName);
					FilesService::GetInstance()->DeleteFile($args['group'], $fileName);
				});
			}
			else
			{
				FilesService::GetInstance()->DeleteFile($args['group'], $fileName);
			}

			return $this->EmptyApiResponse($response);
		});
	}

	/**
	 * GET /api/files/{group}/{fileName} - streams the given file with a type from
	 * INLINE_SERVED_TYPES when its content is one of those (Content-Disposition: inline), and as
	 * an application/octet-stream download otherwise (Content-Disposition: attachment). Always
	 * sent with Cache-Control: private, no-store and X-Content-Type-Options: nosniff.
	 * {fileName} may also be two BASE64 encoded names joined by "_" (actual file name +
	 * download file name). Query parameters force_serve_as=picture with optional
	 * best_fit_height/best_fit_width serve a downscaled image variant, at the nearest of ALLOWED_BEST_FIT_SIZES. A file that does
	 * not exist is a 404; an invalid group or filename is a 400, which it was not before
	 * wave 2 - every failure here used to be re-thrown as a 404, so "you asked wrongly"
	 * and "it is not here" were the same answer.
	 */
	public function ServeFile(Request $request, Response $response, array $args)
	{
		return $this->HandleApiCall($response, function () use ($args, $request, $response)
		{
			$this->CheckGroupIsKnown($args['group']);

			if (str_contains($args['fileName'], '_'))
			{
				$fileInfo = explode('_', $args['fileName']);
				$fileName = $this->CheckFileName($fileInfo[0]);
				$fileNameOutput = $this->CheckFileName($fileInfo[1]);
			}
			else
			{
				$fileName = $this->CheckFileName($args['fileName']);
				$fileNameOutput = $fileName;
			}

			$this->CheckGroupReadPermission($request, $args['group'], $fileName);

			$storedName = $this->GetStoredName($args['group'], $fileName, $request->getQueryParams());

			$storage = FileStorage::GetInstance();
			$stream = $storage->Read($args['group'], $storedName);

			if ($stream !== null)
			{
				$mimeType = $storage->GetMimeType($args['group'], $storedName);

				if (in_array($mimeType, self::INLINE_SERVED_TYPES))
				{
					$disposition = 'inline';
				}
				else
				{
					// Whatever this turned out to be, it is handed over as bytes to save,
					// not as a document to render in this origin
					$disposition = 'attachment';
					$mimeType = 'application/octet-stream';
				}

				$response = $response->withHeader('Cache-Control', 'private, no-store');
				$response = $response->withHeader('Content-Type', $mimeType);
				// Load-bearing, not belt and braces: a GIF/HTML polyglot passes getimagesize
				// and sniffs as image/gif, so it is served inline - and it stays an image
				// only because this header stops the browser sniffing its way to text/html.
				// Removing this re-opens that path even with the checks above intact.
				$response = $response->withHeader('X-Content-Type-Options', 'nosniff');
				// RFC 5987 encoded, so a quote in the name cannot end the parameter
				$response = $response->withHeader('Content-Disposition', $disposition . '; filename*=UTF-8\'\'' . rawurlencode($fileNameOutput));
				return $response->withBody(new Stream($stream));
			}
			else
			{
				throw new EObjectNotFound('File not found');
			}
		});
	}

	/**
	 * PUT /api/files/{group}/{fileName} - stores the raw request body as a new file,
	 * streamed into the configured storage in 1 MB chunks. Fails when the file already
	 * exists (exclusive create), when the extension is not one the group accepts, or when
	 * a file stored under an image extension is not an image. Returns 204 on success, 413
	 * when the body exceeds the effective upload limit, 415 when the request names a
	 * Content-Type that is consumed before the body can be read (JSON, form, XML,
	 * multipart; see CheckUploadMediaType()), or a 400 error response.
	 *
	 * Any other Content-Type, or none, stores the bytes as sent (issue #1035).
	 */
	public function UploadFile(Request $request, Response $response, array $args)
	{
		return $this->HandleApiCall($response, function () use ($args, $request, $response)
		{
			$fileName = $this->AuthorizedWriteName($request, $args, 'PUT');
			$this->CheckFileExtension($args['group'], $fileName);

			// A stored name in the derivative form is served as the cached resize of its
			// original, so uploading one before the real resize exists replaced what the
			// original's readers are shown (#920 addendum). Only FilesService makes them.
			if (FilesService::RootOf($fileName) !== $fileName)
			{
				throw new EInvalidApiQuery('A file name cannot have the form of a resized picture');
			}

			$storage = FileStorage::GetInstance();
			if ($args['group'] === 'userfiles')
			{
				// Authorized before the exclusive create can say whether the name exists, and
				// under the ownership lock so no reference is attached in between (#920)
				DatabaseService::GetInstance()->InTransaction(function () use ($request, $args, $fileName, $storage)
				{
					UserfileOwnerPolicy::LockOwnership();
					UserfileOwnerPolicy::CheckByteMutation($request, $fileName);
					$storage->Create($args['group'], $fileName, $this->GetRequestBodyStream($request));
				});
			}
			else
			{
				$storage->Create($args['group'], $fileName, $this->GetRequestBodyStream($request));
			}

			// A name ending in .png that holds a script is the whole of the problem, so
			// what was stored has to be what the extension said it was.
			//
			// Two limits worth knowing. This runs *after* the body is stored, so it bounds
			// what can be served, not what can be written - what bounds the write is the
			// FILE_STORAGE_MAX_SIZE_MB cap the storage enforces while streaming (sweep
			// S10). And it only fires for IMAGE_EXTENSIONS, so the bmp/tif/tiff/heic that
			// GROUP_ALLOWED_EXTENSIONS admits into userfiles are stored unvalidated; they
			// are safe because they sniff to a type outside INLINE_SERVED_TYPES and are
			// therefore downloaded rather than rendered.
			if (in_array(strtolower(pathinfo($fileName, PATHINFO_EXTENSION)), self::IMAGE_EXTENSIONS)
				&& !$this->IsStoredFileAnImage($storage, $args['group'], $fileName))
			{
				$storage->Delete($args['group'], $fileName);
				throw new \Exception('File is not a valid image');
			}

			return $this->EmptyApiResponse($response);
		});
	}

	/**
	 * A self editor can upload a fresh name before attaching it, or delete their own
	 * picture. A filename is caller-writable and non-unique (#177). If another user
	 * claims it, require the operation's grant and authority over every other owner.
	 */
	private function CheckUserPictureWrite(Request $request, string $fileName, string $operation, bool $selfEditor): void
	{
		$otherOwners = $this->DB->users()->where('picture_file_name', FilesService::DerivativeChain($fileName))
			->where('id != ?', (int)VICTUAL_USER_ID)->fetchAll();
		$own = defined('VICTUAL_USER_PICTURE_FILE_NAME') && $fileName === VICTUAL_USER_PICTURE_FILE_NAME;
		if (count($otherOwners) === 0 && ($operation === 'PUT' || $own))
		{
			return;
		}

		if ($selfEditor)
		{
			User::CheckPermission($request, self::GROUP_WRITE_PERMISSIONS['userpictures'][$operation]);
		}

		foreach ($otherOwners as $owner)
		{
			User::CheckMayAdminister($request, (int)$owner->id);
		}
	}

	/**
	 * BASE64 decodes $fileName and returns it; throws when the decoded name is not a valid filename.
	 */
	protected function CheckFileName(string $fileName)
	{
		if (IsValidFileName(base64_decode($fileName)))
		{
			$fileName = base64_decode($fileName);
		}
		else
		{
			throw new EInvalidApiQuery('Invalid filename');
		}

		return $fileName;
	}

	/**
	 * Refuses, with 415 and nothing stored, an upload whose Content-Type is one that is
	 * consumed before UploadFile() can read the body.
	 *
	 * The body parsing middleware reads a JSON, form encoded or XML body, and PHP reads a
	 * multipart/form-data one, before GetRequestBodyStream() detaches the stream, so such an
	 * upload used to answer 204 and store 0 bytes (issue #1035, found by the 0.5.0 restore
	 * drill). Every other type, application/pdf and image/png included, was never affected
	 * and keeps storing its bytes, as does an absent or empty header.
	 *
	 * The match is Slim's own (BodyParsingMiddleware::parseBody()): the media type without
	 * its parameters, lowercased; when it is not one of the parsers registered by name, the
	 * part after its last "+" is looked up as application/<suffix> (RFC 6839), so
	 * "application/vnd.api+json" and "text/foo+xml" are consumed too.
	 *
	 * @throws HttpException 415 when the media type is one of those
	 */
	protected function CheckUploadMediaType(Request $request): void
	{
		$mediaType = self::MediaTypeOf($request);

		if (!in_array($mediaType, self::CONSUMED_MEDIA_TYPES, true))
		{
			$parts = explode('+', $mediaType);
			$mediaType = count($parts) >= 2 ? 'application/' . $parts[count($parts) - 1] : $mediaType;
		}

		if (in_array($mediaType, self::CONSUMED_MEDIA_TYPES, true))
		{
			throw new HttpException($request, 'Send the file as application/octet-stream; this content type is parsed as form or structured data.', 415);
		}
	}

	/**
	 * The request body as a readable stream, for the storage to consume.
	 *
	 * detach() hands over the underlying resource, which is php://input for a raw PUT.
	 * Nothing downstream reads the request body again. When it has already been consumed
	 * (the body parsing middleware does that for a form encoded or JSON content type) the
	 * detached resource is at EOF and the stored file would be empty. UploadFile() refuses
	 * those content types with a 415 (CheckUploadMediaType()) before it gets here.
	 *
	 * @return resource|string
	 */
	protected function GetRequestBodyStream(Request $request)
	{
		$stream = $request->getBody()->detach();

		return $stream === null ? (string)$request->getBody() : $stream;
	}

	/**
	 * Whether what was just stored under $fileName really is an image.
	 *
	 * getimagesizefromstring() rather than getimagesize(), which needs a path the database
	 * backend cannot supply. Same detection code over the same bytes; the difference is
	 * that this holds the file in memory, bounded by the upload cap.
	 */
	protected function IsStoredFileAnImage(FileStorage $storage, string $group, string $fileName): bool
	{
		$stream = $storage->Read($group, $fileName);
		if ($stream === null)
		{
			return false;
		}

		$content = stream_get_contents($stream);
		fclose($stream);

		return $content !== false && getimagesizefromstring($content) !== false;
	}

	/**
	 * Snaps a requested best-fit size to the nearest of ALLOWED_BEST_FIT_SIZES.
	 *
	 * Snapping rather than refusing so that a client asking for a size nobody listed keeps
	 * getting a picture; what it bounds is how many distinct copies of one image can be
	 * decoded and stored (sweep S10). A tie goes to the smaller size.
	 */
	protected function ClampBestFitSize($requested): int
	{
		$requested = (int)$requested;
		$nearest = self::ALLOWED_BEST_FIT_SIZES[0];

		foreach (self::ALLOWED_BEST_FIT_SIZES as $allowed)
		{
			if (abs($allowed - $requested) < abs($nearest - $requested))
			{
				$nearest = $allowed;
			}
		}

		return $nearest;
	}

	/**
	 * Resolves which stored file answers this request; when the query parameters ask for
	 * force_serve_as=picture, a downscaled variant honoring best_fit_height/best_fit_width
	 * is created and its name returned instead.
	 */
	protected function GetStoredName(string $group, string $fileName, array $queryParams = [])
	{
		$forceServeAs = null;
		if (isset($queryParams['force_serve_as']) && !empty($queryParams['force_serve_as']))
		{
			$forceServeAs = $queryParams['force_serve_as'];
		}

		if ($forceServeAs == FilesService::FILE_SERVE_TYPE_PICTURE)
		{
			$bestFitHeight = null;
			if (isset($queryParams['best_fit_height']) && !empty($queryParams['best_fit_height']) && is_numeric($queryParams['best_fit_height']))
			{
				$bestFitHeight = $this->ClampBestFitSize($queryParams['best_fit_height']);
			}

			$bestFitWidth = null;
			if (isset($queryParams['best_fit_width']) && !empty($queryParams['best_fit_width']) && is_numeric($queryParams['best_fit_width']))
			{
				$bestFitWidth = $this->ClampBestFitSize($queryParams['best_fit_width']);
			}

			// userfiles only: the owner rule reduces a derivative name to its root original, so a
			// request naming one derives from the root and never makes a derivative of a
			// derivative. Every other group derives from the name as asked, as it always did -
			// reducing it there would let a name the caller wrote themselves (the own-picture
			// exception) reach a thumbnail of somebody else's original.
			$source = $group === 'userfiles' ? FilesService::RootOf($fileName) : $fileName;

			return FilesService::GetInstance()->DownscaleImage($group, $source, $bestFitHeight, $bestFitWidth);
		}

		return $fileName;
	}
}
